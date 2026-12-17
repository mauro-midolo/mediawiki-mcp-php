<?php
declare(strict_types=1);

function mcpSign(string $scope,array $fields): string {
    global $cfg;
    $key=hash_hmac('sha256','wiki-mcp/0.7/'.$scope,$cfg['bot_password'],true);
    return hash_hmac('sha256',encode($fields),$key);
}
function catalogTools(array $cfg,bool $oauth): array {
    $out=[];
    $title=['type'=>'string','minLength'=>1,'maxLength'=>255];
    $num=['type'=>'integer','minimum'=>1];
    $paging=['limit'=>$num+['maximum'=>50,'default'=>20],
             'cursor'=>['type'=>'string','minLength'=>1,'maxLength'=>8192]];
    $add=static function(string $name,string $desc,array $props,array $required=[],bool $write=false) use (&$out){
        $out[$name]=['name'=>$name,'description'=>$desc,
            'inputSchema'=>['type'=>'object','properties'=>(object)$props,'required'=>$required,'additionalProperties'=>false],
            'annotations'=>['readOnlyHint'=>!$write,'destructiveHint'=>$write,'openWorldHint'=>true]];
    };
    $more=' Pass nextCursor as cursor with the same filters to continue.';
    $add('list-pages','List pages by title prefix and namespace (default 0). Filter redirects with all, only or exclude.'.$more,
        ['namespace'=>['type'=>'integer','minimum'=>0,'maximum'=>2147483647],'prefix'=>$title,
        'redirect'=>['type'=>'string','minLength'=>3,'maxLength'=>7,'enum'=>['all','only','exclude']]]+$paging);
    $add('list-categories','List categories with page, subcategory and file counts. Omit the namespace from prefix.'.$more,
        ['prefix'=>$title]+$paging);
    $add('get-category-members','List direct members of a category. Use its bare name and optional kind.'.$more,
        ['category'=>$title,'kind'=>['type'=>'string','minLength'=>3,'maxLength'=>6,'enum'=>['all','page','subcat','file']]]+$paging,['category']);
    $add('get-backlinks','List pages linking directly to a title, including missing titles.'.$more,['title'=>$title]+$paging,['title']);
    $add('get-orphan-pages','List orphaned pages from the MediaWiki Lonelypages report.'.$more,$paging);
    $add('get-broken-links','Without title show Wantedpages. With title check internal links on that page. Follow nextCursor even when items is empty.'.$more,['title'=>$title]+$paging);
    $add('get-file','Return file metadata, description and usages. Use the bare filename or File: prefix. Optional dataPart returns 24 KiB base64 chunks for local PNG, JPEG or PDF files up to 512 KiB.'.$more,
        ['filename'=>$title,'dataPart'=>$num+['maximum'=>22]]+$paging,['filename']);
    $add('compare-revisions','Compare two revisions of the same page. Omit toRevision for the current one. Use the older revision as fromRevision for a restore preview.',
        ['title'=>$title,'fromRevision'=>$num,'toRevision'=>$num,'part'=>$num],['title','fromRevision']);
    if (!$oauth && ($cfg['allow_write']??false)===true && ($cfg['allow_restore']??false)===true)
        $add('restore-revision','Require fresh explicit user approval. Copy restorePreview fields from compare-revisions and add reason and confirmed=true. Preserve history. Never retry automatically.',
        ['title'=>$title,'revision'=>$num,'targetRevision'=>$num,'ticket'=>['type'=>'string','minLength'=>75,'maxLength'=>75],
        'reason'=>['type'=>'string','minLength'=>1,'maxLength'=>180],'confirmed'=>['type'=>'boolean','const'=>true]],
        ['title','revision','targetRevision','ticket','reason','confirmed'],true);
    return $out;
}
function mcpPage(CurlHandle $ch,string $api,string $title): array {
    $q=requestApi($ch,$api,['action'=>'query','assert'=>'user','prop'=>'info','inprop'=>'protection','titles'=>$title],true);
    $p=onePage($q['query']??[]);
    if (empty($p['pageid']) || empty($p['lastrevid'])) throw new RuntimeException("Page or revision unavailable.");
    return $p;
}
function mcpContinue(string $fingerprint,string $cursor): array {
    if ($cursor==='') return [];
    [$data,$signature]=array_pad(explode('.',$cursor,2),2,'');
    if (!hash_equals(mcpSign('cursor',[$fingerprint,$data]),$signature)) throw new RuntimeException("Invalid cursor or changed filters.");
    $fields=json_decode((string)base64_decode(strtr($data,'-_','+/'),true),true);
    if (!is_array($fields)) throw new RuntimeException("Invalid cursor.");
    return $fields;
}
function mcpFileBytes(CurlHandle $ch,array $info,int $part): array {
    $url=$info['url']??'';
    $size=$info['size']??0;
    global $cfg;
    $dir=$cfg['images_path']??'/images/';
    if (!preg_match('~^/(?:[A-Za-z0-9_-]+/)+$~D',$dir)) throw new RuntimeException("Invalid images_path");
    $prefix=explode('/',substr($cfg['api'],8),2)[0];
    $prefix='https://'.$prefix.$dir;
    $path=parse_url($url,PHP_URL_PATH);
    if (!is_int($size)||$size<1||$size>524288||!in_array($info['mime']??'',['image/png','image/jpeg','application/pdf'],true))
        throw new RuntimeException("Only PNG, JPEG and PDF files up to 512 KiB are supported.");
    if (!is_string($path)||!str_starts_with($url,$prefix) ||
        preg_match('~[?#\\\\]|(?:^|/)\\.\\.?(?:/|$)|[\\x00-\\x1f]~',rawurldecode($url)) ||
        !preg_match('/\\.(?:png|jpe?g|pdf)$/iD',$path))
        throw new RuntimeException("Outside the configured local image directory. Request metadata only.");
    $bytes='';
    if (!curl_setopt_array($ch,[CURLOPT_URL=>$url,CURLOPT_HTTPGET=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,CURLOPT_WRITEFUNCTION=>static function($ch,$s) use (&$bytes){
            if (strlen($bytes)+strlen($s)>524288) return 0;
            $bytes.=$s;
            return strlen($s);
        }]) || !curl_exec($ch)||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200 || strlen($bytes)!==$size ||
        !hash_equals(strtolower($info['sha1']??''),sha1($bytes))) throw new RuntimeException("File unavailable or changed. Fetch metadata again.");
    $chunk=24576;
    $parts=(int)ceil($size/$chunk);
    if ($part>$parts) throw new RuntimeException("Part not found.");
    return ['part'=>$part,'parts'=>$parts,'base64'=>base64_encode(substr($bytes,($part-1)*$chunk,$chunk))];
}
function catalogList(CurlHandle $ch,string $api,string $name,array $a): array {
    $limit=$a['limit']??20;
    $title=$a['title']??'';
    $prefix=$a['prefix']??'';
    $params=['action'=>'query','assert'=>'user'];
    $extra=[];
    $key='';
    switch ($name) {
    case 'list-pages':
        $key='allpages';
        $params+=['list'=>$key,'aplimit'=>$limit,'apnamespace'=>$a['namespace']??0,
            'apfilterredir'=>['all'=>'all','only'=>'redirects','exclude'=>'nonredirects'][$a['redirect']??'all']];
        if ($prefix!=='') $params['apprefix']=$prefix;
        break;
    case 'list-categories':
        $key='allcategories';
        $params+=['list'=>$key,'aclimit'=>$limit,'acprop'=>'size|hidden'];
        if ($prefix!=='') $params['acprefix']=$prefix;
        break;
    case 'get-category-members':
        $key='categorymembers';
        $cat=trim(preg_replace('/^(?:Category|Categoria):/iu','',trim($a['category'])));
        if ($cat==='') throw new RuntimeException("Category required.");
        $params+=['list'=>$key,'cmtitle'=>'Category:'.$cat,'cmprop'=>'ids|title|type','cmlimit'=>$limit];
        if (($a['kind']??'all')!=='all') $params['cmtype']=$a['kind'];
        break;
    case 'get-backlinks':
        $key='backlinks';
        $params+=['list'=>$key,'bltitle'=>$title,'bllimit'=>$limit];
        break;
    case 'get-broken-links':
        if ($title!=='') {
            $p=mcpPage($ch,$api,$title);
            $params+=['generator'=>'links','pageids'=>$p['pageid'],'gpllimit'=>$limit,'prop'=>'info'];
            $extra=['source'=>$p['title'],'revision'=>$p['lastrevid']];
            $key='pages';
            break;
        }
    case 'get-orphan-pages':
        $key='querypage';
        $params+=['list'=>$key,'qppage'=>$name==='get-orphan-pages'?'Lonelypages':'Wantedpages','qplimit'=>$limit];
        break;
    case 'get-file':
        $file=trim(preg_replace('/^(?:File|Image|Immagine):/iu','',trim($a['filename'])));
        if ($file==='') throw new RuntimeException("Filename required.");
        $params+=['prop'=>'imageinfo|fileusage|revisions','titles'=>'File:'.$file,'iiprop'=>'url|size|mime|timestamp|sha1|user|mediatype',
            'iilimit'=>1,'fulimit'=>$limit,'rvprop'=>'content','rvslots'=>'main'];
        break;
    default: throw new RuntimeException("Tool unavailable.");
    }
    $fingerprint=hash('sha256',encode([$name,$params,$extra]));
    $next=mcpContinue($fingerprint,$a['cursor']??'');
    $r=requestApi($ch,$api,$params+$next,true);
    $q=$r['query']??[];
    if (isset($r['warnings'])&&!$q) throw new RuntimeException("Incomplete MediaWiki response.");
    $continuation=$r['continue']??[];
    $items=$q[$key]??[];
    if ($key==='querypage') {
        if (!isset($items['name'])||!empty($items['disabled'])) throw new RuntimeException("MediaWiki report disabled.");
        $extra=['report'=>$items['name'],'cached'=>$items['cached']??false,'cachedAt'=>$items['cachedtimestamp']??null];
        $items=array_map(static fn($v)=>array_intersect_key($v,array_flip(['ns','title','value'])), $items['results']??[]);
    } elseif ($key==='pages') {
        $extra['examined']=count($items);
        $items=array_values(array_map(static fn($p)=>['title'=>$p['title'],'ns'=>$p['ns']],
            array_filter($items,static fn($p)=>isset($p['missing'])&&!isset($p['invalid']))));
    } elseif ($name==='get-file') {
        $p=onePage($q);
        $info=$p['imageinfo'][0]??null;
        if ($p['ns']!==6||!is_array($info)) throw new RuntimeException("File missing or inaccessible.");
        $description=$p['revisions'][0]['slots']['main']['content']??'';
        preg_match('/^.{0,4000}/us',$description,$first);
        $extra=['title'=>$p['title'],'file'=>$info,'description'=>$first[0]??'','descriptionTruncated'=>strlen($description)>strlen($first[0]??'')];
        $items=$p['fileusage']??[];
        $continuation=isset($continuation['fucontinue'])?['continue'=>'-||','fucontinue'=>$continuation['fucontinue']]:[];
        if (isset($a['dataPart'])) $extra['data']=mcpFileBytes($ch,$info,$a['dataPart']);
    }
    $cursor=null;
    if ($continuation) {
        $data=rtrim(strtr(base64_encode(encode($continuation)),'+/','-_'),'=');
        $cursor=$data.'.'.mcpSign('cursor',[$fingerprint,$data]);
    }
    return $extra+['items'=>array_values($items),'nextCursor'=>$cursor];
}
function restoreSeal(array $page,int $target,int $until): string {
    return $until.'.'.mcpSign('restore',[$page['title'],$page['pageid'],$page['lastrevid'],$target,$until]);
}
function compareOrRestore(CurlHandle $ch,string $api,string $name,array $a): array {
    global $cfg;
    $p=mcpPage($ch,$api,$a['title']);
    $restore=$name==='restore-revision';
    $current=$p['lastrevid'];
    $old=$restore?$a['targetRevision']:$a['fromRevision'];
    $new=$restore?$a['revision']:($a['toRevision']??$current);
    if ($old===$new) throw new RuntimeException("Choose two different revisions.");
    $eligible=$p['ns']===0 && ($p['contentmodel']??'')==='wikitext' && ($p['protection']??null)===[]
        && $current===$new && $old<$current && $cfg['mode']==='bearer'
        && ($cfg['allow_write']??false)===true && ($cfg['allow_restore']??false)===true;
    if ($restore) {
        $until=(int)substr($a['ticket'],0,10);
        if (!$eligible || $a['title']!==$p['title'] || $until<time() || $until>time()+300 ||
            !hash_equals(restoreSeal($p,$old,$until),$a['ticket']))
            throw new RuntimeException("Page changed, protected, ineligible or preview expired. Run compare-revisions again.");
        $session=requestApi($ch,$api,['action'=>'query','assert'=>'user','meta'=>'tokens|userinfo|siteinfo','type'=>'csrf','siprop'=>'general'],true)['query']??[];
        $token=$session['tokens']['csrftoken']??'';
        $home=$session['general']['mainpage']??'';
        if (!$home || str_replace('_',' ',$home)===$p['title'] ||
            ($session['userinfo']['name']??'')!==$cfg['account']||strlen($token)<5) throw new RuntimeException("Invalid homepage, identity or token.");
        $out=requestApi($ch,$api,['action'=>'edit','assert'=>'user','pageid'=>$p['pageid'],
            'undo'=>$current,'undoafter'=>$old,'baserevid'=>$current,'nocreate'=>1,'token'=>$token,
            'summary'=>'[Wiki MCP] Restore revision '.$old.' · '.$a['reason']],true)['edit']??[];
        if (($out['result']??null)!=='Success') throw new RuntimeException("Unknown outcome. Check history before retrying.");
        return ['title'=>$p['title'],'targetRevision'=>$old,'previousRevision'=>$current,
            'newRevision'=>$out['newrevid']??null,'unchanged'=>isset($out['nochange'])];
    }
    $c=requestApi($ch,$api,['action'=>'compare','assert'=>'user','fromrev'=>$old,'torev'=>$new,'prop'=>'ids|title|diff'],true)['compare']??[];
    if (($c['fromid']??null)!==$p['pageid']||($c['toid']??null)!==$p['pageid']||
        ($c['fromrevid']??null)!==$old||($c['torevid']??null)!==$new||!is_string($c['body']??null))
        throw new RuntimeException("Revisions unavailable or from another page.");
    $html=$c['body'];
    $lines=[];
    foreach (explode('</td>',$html) as $cell) {
        if (str_contains($cell,'mw-diff-left-')) continue;
        if (!preg_match('/<td[^>]*class="[^"]*diff-(deletedline|addedline|lineno)\\b[^"]*"[^>]*>/i',$cell,$m)) continue;
        $value=html_entity_decode(strip_tags(explode($m[0],$cell,2)[1]),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $lines[]=match($m[1]){'deletedline'=>'- ','addedline'=>'+ ',default=>'@@ '}.$value;
    }
    $diff=implode("\n",$lines);
    if ($html!=='' && !$lines) $diff=html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
    preg_match_all('/.{1,12000}/us',$diff,$m);
    $parts=$m[0]?:[''];
    $part=$a['part']??1;
    if (!isset($parts[$part-1])) throw new RuntimeException("Part not found.");
    $r=['title'=>$p['title'],'fromRevision'=>$old,'toRevision'=>$new,'currentRevision'=>$current,
        'part'=>$part,'parts'=>count($parts),'diff'=>$parts[$part-1],'direction'=>'- before, + after'];
    if ($eligible && $html!=='' && $part===count($parts)) {
        $home=requestApi($ch,$api,['action'=>'query','assert'=>'user','meta'=>'siteinfo','siprop'=>'general'],true)['query']['general']['mainpage']??'';
        if ($home!=='' && str_replace('_',' ',$home)!==$p['title']) {
            $until=time()+300;
            $r['restorePreview']=['title'=>$p['title'],'revision'=>$current,'targetRevision'=>$old,'ticket'=>restoreSeal($p,$old,$until)];
            $r['expiresUTC']=gmdate('c',$until);
            $r['notice']='No changes made. Restoring will revert later edits. Request explicit approval.';
        }
    }
    return $r;
}
function catalogOperation(string $api,string $name,array $args): array {
    $ch=loginWiki($api);
    return in_array($name,['compare-revisions','restore-revision'],true)
        ?compareOrRestore($ch,$api,$name,$args):catalogList($ch,$api,$name,$args);
}
