<?php
declare(strict_types=1);

require_once __DIR__.'/advanced.php';
function extraTools(array $cfg,bool $oauth): array {
    $all=catalogTools($cfg,$oauth);
    $add=static function(string $name,string $desc,array $props=[],bool $write=false,bool $destructive=false) use (&$all) {
        $all[$name]=['name'=>$name,'description'=>$desc,
            'inputSchema'=>['type'=>'object','properties'=>(object)$props,'required'=>array_keys($props),'additionalProperties'=>false],
            'annotations'=>['readOnlyHint'=>!$write,'destructiveHint'=>$destructive,'openWorldHint'=>true]];
    };
    $title=['type'=>'string','minLength'=>1,'maxLength'=>255];
    $rev=['type'=>'integer','minimum'=>1];
    $text=['type'=>'string','minLength'=>1,'maxLength'=>120000];
    $why=['reason'=>['type'=>'string','minLength'=>1,'maxLength'=>180]];
    $page=['title'=>$title];
    $existing=$page+['revision'=>$rev];
    $add('check-permissions','Check effective bot permissions without writing.');
    $add('get-categories','List up to 50 categories for one page.',$page);
    $add('get-page-history','Read the 20 latest revisions of a page.',$page);
    $add('get-recent-changes','Read the latest 20 edits and creations in the main namespace.');
    if ($oauth) return $all; // Read-only OAuth.
    if (($cfg['allow_write']??false)===true) {
        $add('create-page','Create a new page in the main namespace using wikitext.',$page+['text'=>$text]+$why,true);
        $add('update-page','Replace all wikitext. First read every part with fetch and supply metadata.revision.',$existing+['text'=>$text]+$why,true,true);
        $add('append-page','Append wikitext using metadata.revision from fetch.',$existing+['text'=>$text]+$why,true);
        $add('move-page','Move a page and leave a redirect. Supply the revision from fetch.',$existing+['destination'=>$title]+$why,true,true);
    }
    if (($cfg['allow_upload']??false)===true)
        $add('upload-file','Upload a new PNG, JPEG or PDF up to 512 KiB. Use plain base64 without a data URI. Do not overwrite files.',
            ['filename'=>$title,'base64'=>['type'=>'string','maxLength'=>699052,'minLength'=>4]]+$why,true);
    if (($cfg['allow_delete']??false)===true) {
        $add('prepare-delete','Show the user the title, revision and reason. Wait for fresh explicit approval before delete-page.',$page+$why);
        $add('delete-page','Delete one page only after explicit confirmation. Copy title, reason, revision and ticket from prepare-delete. Never retry automatically.',
            $existing+$why+['ticket'=>['type'=>'string','minLength'=>75,'maxLength'=>75],
            'confirmed'=>['type'=>'boolean','const'=>true]],true,true);
    }
    return $all;
}
function validateArgs(array $schema,array $args): void {
    global $id;
    $props=(array)$schema['properties'];
    if (array_diff_key($args,$props) || array_diff($schema['required'],array_keys($args))) rpc($id,'Invalid arguments',-32602);
    foreach ($args as $k=>$v) {
        $rule=$props[$k];
        $valid=match($rule['type']) {
            'integer'=>is_int($v)&&$v>=($rule['minimum']??1)&&$v<=($rule['maximum']??PHP_INT_MAX),
            'boolean'=>$v===true,
            'string'=>is_string($v)&&trim($v)!==''&&strlen($v)<=4*$rule['maxLength']&&
                preg_match_all('/./us',$v)>=$rule['minLength']&&preg_match_all('/./us',$v)<=$rule['maxLength'],
            default=>false
        };
        if (!$valid || (isset($rule['enum'])&&!in_array($v,$rule['enum'],true)) || (is_string($v) && (str_contains($v,chr(0)) || ($k!=='text' && preg_match('/[\\x00-\\x1f]/',$v)))))
            rpc($id,'Invalid argument: '.$k,-32602);
        if (in_array($k,['title','destination','id','filename','category','prefix'],true) && strpbrk($v,'|#')!==false) rpc($id,'Invalid title',-32602);
    }
}
function onePage(array $data): array {
    $p=$data['pages'][0]??null;
    if (!is_array($p)||isset($p['invalid'])||!isset($p['title'],$p['ns'])) throw new RuntimeException("Invalid title.");
    return $p;
}
function proof(array $snapshot,int $expires): string {
    global $cfg;
    $key=hash_hmac('sha256','wiki-mcp/delete/v1',$cfg['bot_password'],true);
    return $expires.'.'.hash_hmac('sha256',encode([$snapshot,$expires]),$key);
}
function operation(string $api,string $name,array $a): array {
    global $cfg;
    if (isset(catalogTools($cfg,$cfg['mode']==='oauth')[$name])) return catalogOperation($api,$name,$a);
    $title=$a['title']??'';
    if ($name==='get-recent-changes') {
        $r=wiki($api,['list'=>'recentchanges','rcnamespace'=>0,'rctype'=>'edit|new','rcprop'=>'title|ids|timestamp|user|comment','rclimit'=>20]);
        return ['changes'=>$r['recentchanges']??[]];
    }
    if ($name==='get-categories'||$name==='get-page-history') {
        $params=$name==='get-categories'?['prop'=>'categories','cllimit'=>50]:
            ['prop'=>'revisions','rvprop'=>'ids|timestamp|user|comment','rvlimit'=>20];
        $p=onePage(wiki($api,['titles'=>$title]+$params));
        if (isset($p['missing'])) throw new RuntimeException("Page missing.");
        return $p;
    }
    $ch=loginWiki($api);
    $query=static function(array $fields) use ($api,$ch) {
        return requestApi($ch,$api,['action'=>'query','assert'=>'user']+$fields,true)['query']??[];
    };
    $info=$query(['meta'=>'userinfo|tokens|siteinfo','uiprop'=>'rights','type'=>'csrf','siprop'=>'general']);
    $user=$info['userinfo']??[];
    if (($user['name']??'')!==$cfg['account']) throw new RuntimeException("Unexpected bot identity.");
    $rights=array_values(array_intersect(['read','edit','createpage','move','upload','delete'],$user['rights']??[]));
    if ($name==='check-permissions') return ['user'=>$user['name'],'rights'=>$rights,'deleteRight'=>in_array('delete',$rights,true),
        'enabledTools'=>array_merge(['search','fetch'],array_keys(extraTools($cfg,$cfg['mode']==='oauth')))];
    $csrf=$info['tokens']['csrftoken']??'';
    if (!is_string($csrf)||strlen($csrf)<5) throw new RuntimeException("Missing CSRF token.");
    $write=static function(string $action,array $fields) use ($api,$ch,$csrf) {
        $r=requestApi($ch,$api,['action'=>$action,'assert'=>'user','token'=>$csrf]+$fields,true);
        $out=$r[$action]??null;
        if (!is_array($out)|| (in_array($action,['upload','edit'],true)&&($out['result']??null)!=='Success'))
            throw new RuntimeException("Unconfirmed operation or MediaWiki warning. Inspect the wiki before retrying.");
        return array_intersect_key($out,array_flip(['result','title','pageid','oldrevid','newrevid','logid','from','to','filename','nochange']));
    };
    $reason='[Wiki MCP] '.$a['reason'];
    if ($name==='upload-file') {
        $file=$a['filename'];
        $bytes=base64_decode($a['base64'],true);
        if (!preg_match('/^[\\pL\\pN _-]+\\.(png|jpe?g|pdf)$/iuD',$file,$match)||!$bytes||strlen($bytes)>524288)
            throw new RuntimeException("Invalid filename, format or size.");
        $type=match(strtolower($match[1])){'png'=>'image/png','pdf'=>'application/pdf',default=>'image/jpeg'};
        if (!str_starts_with($bytes,match($type){'image/png'=>"\x89PNG\r\n\x1a\n",'application/pdf'=>'%PDF-',default=>"\xff\xd8\xff"}))
            throw new RuntimeException("Invalid file signature.");
        return $write('upload',['filename'=>$file,'comment'=>$reason,'file'=>new CURLStringFile($bytes,$file,$type)]);
    }
    $p=onePage($query(['titles'=>$title,'prop'=>'info','inprop'=>'protection']));
    if ($p['ns']!==0) throw new RuntimeException("Writes are restricted to the main namespace.");
    if ($name==='create-page') {
        if (!isset($p['missing'])) throw new RuntimeException("Page already exists.");
        return $write('edit',['title'=>$p['title'],'createonly'=>1,'text'=>$a['text'],'summary'=>$reason]);
    }
    if (empty($p['pageid'])||empty($p['lastrevid'])) throw new RuntimeException("Page missing.");
    if (isset($a['revision']) && $a['revision']!==$p['lastrevid']) throw new RuntimeException("Revision changed. Read the page again.");
    if (in_array($name,['prepare-delete','delete-page'],true)) {
        if (!in_array('delete',$rights,true)) throw new RuntimeException("Bot lacks delete permission.");
        $main=$info['general']['mainpage']??'';
        if (!$main || str_replace('_',' ',$main)===$p['title'] || ($p['protection']??null)!==[])
            throw new RuntimeException("Homepage, protected page or unknown configuration.");
        $snapshot=['title'=>$p['title'],'pageid'=>$p['pageid'],'revision'=>$p['lastrevid'],'reason'=>$a['reason']];
        if ($name==='prepare-delete') {
            $expires=time()+300;
            return $snapshot+['ticket'=>proof($snapshot,$expires),'expiresUTC'=>gmdate('c',$expires),
                'notice'=>'No deletion performed. Ask for explicit confirmation for this page.'];
        }
        $expiry=(int)substr($a['ticket'],0,10);
        if ($expiry<time()||$expiry>time()+300||$title!==$p['title']||!hash_equals(proof($snapshot,$expiry),$a['ticket']))
            throw new RuntimeException("Invalid or expired preview. Run prepare-delete again.");
        return $write('delete',['pageid'=>$p['pageid'],'reason'=>$reason]);
    }
    if ($name==='move-page') {
        $dest=onePage($query(['titles'=>$a['destination'],'prop'=>'info']));
        if ($dest['ns']!==0||!isset($dest['missing'])) throw new RuntimeException("Destination exists or is outside the main namespace.");
        return $write('move',['fromid'=>$p['pageid'],'to'=>$dest['title'],'reason'=>$reason]);
    }
    if (!in_array($name,['update-page','append-page'],true)) throw new RuntimeException("Operation not allowed.");
    return $write('edit',['pageid'=>$p['pageid'],'baserevid'=>$p['lastrevid'],'nocreate'=>1,
        ($name==='append-page'?'appendtext':'text')=>$a['text'],'summary'=>$reason]);
}
