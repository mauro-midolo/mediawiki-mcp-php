"""Offline tests using a simulated wiki and the PHP development server."""
import ssl, http.server, threading, tempfile, subprocess, shutil, pathlib, os, hashlib
import urllib.request as web, urllib.error, urllib.parse, json, time, socket
revision=8
deletes=[]
allowed=True
class Wiki(http.server.BaseHTTPRequestHandler):
    def check_transport(self):
        assert self.request_version=='HTTP/1.1'
        assert self.connection.selected_alpn_protocol()=='http/1.1'
    def log_message(self,*a): pass
    def reply(self,obj,cookie):
        self.send_response(200)
        self.send_header('Content-Length',str(len(json.dumps(obj).encode())))
        self.send_header('Set-Cookie','session='+cookie+'; Path=/')
        self.end_headers()
        self.wfile.write(json.dumps(obj).encode())
    def do_GET(self):
        self.check_transport()
        q=urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query)
        assert q['meta']==['tokens'] and 'lgpassword' not in q
        self.reply({'query':{'tokens':{'logintoken':'mock+token'}}},'temp')
    def do_POST(self):
        self.check_transport()
        assert '?' not in self.path
        body=self.rfile.read(int(self.headers['Content-Length']))
        if 'multipart' in self.headers['Content-Type']:
            assert b'upload' in body and b'Verifica.pdf' in body and b'csrf-token' in body and b'ignorewarnings' not in body
            return self.reply({'upload':{'result':'Success'}},'auth')
        q=urllib.parse.parse_qs(body.decode())
        if q['action']==['login']:
            assert self.headers['Cookie']=='session=temp' and q['lgtoken']==['mock+token']
            ok=q['lgname']==['ExampleBot@MCP'] and q['lgpassword']==['mock']
            return self.reply({'login':{'lgusername':'ExampleBot','result':'Success' if ok else 'Failed'}},'auth' if ok else 'bad')
        assert q['assert']==['user'] and self.headers['Cookie']=='session=auth'
        action=q['action'][0]
        if action=='compare':
            cmp=dict(fromid=73,toid=73,fromrevid=int(q['fromrev'][0]),torevid=int(q['torev'][0]),body='<tr><td class="diff-deletedline">prima</td><td class="diff-addedline">dopo</td></tr>')
            return self.reply({'compare':cmp},'auth')
        if q.get('meta')==['siteinfo']:
            return self.reply({'query':{'general':{'mainpage':'Home'}}},'auth')
        if q.get('list') in (['allpages'],['allcategories'],['categorymembers'],['backlinks']):
            data={'query':{q['list'][0]:[{'title':'Caffè'}]}}
            if q['list']==['allpages'] and 'apcontinue' not in q:
                data['continue']={'continue':'-||','apcontinue':'Z'}
            return self.reply(data,'auth')
        if q.get('list')==['querypage']:
            return self.reply({'query':{'querypage':{'name':q['qppage'][0],'results':[{'title':'Caffè'}]}}},'auth')
        if q.get('generator')==['links']:
            return self.reply({'query':{'pages':[dict(title='Assente',ns=0,missing=True),dict(title='OK',ns=0)]}},'auth')
        if 'imageinfo' in q.get('prop',[''])[0]:
            return self.reply({'query':{'pages':[dict(title='File:A.pdf',ns=6,imageinfo=[dict(size=123,url='https://invalid.example/images/test.pdf',mime='application/pdf')])]}},'auth')
        if action!='query':
            assert q['token']==['csrf-token']
            if action=='delete':
                assert q['pageid']==['73'] and 'deletetalk' not in q and 'oldimage' not in q
                deletes.append(73)
            elif action=='edit':
                assert q.get('createonly')==['1'] or (q['baserevid']==['8'] and q['nocreate']==['1'])
            else: assert action=='move'
            return self.reply({action:{'result':'Success','title':'Caffè'}},'auth')
        if q.get('type')==['csrf']:
            rights=['read','edit']+(['delete'] if allowed else [])
            return self.reply({'query':{'userinfo':{'name':'ExampleBot','rights':rights},'tokens':{'csrftoken':'csrf-token'},'general':{'mainpage':'Home'}}},'auth')
        if q.get('prop')==['info'] and 'titles' in q:
            title=q['titles'][0]
            p={'contentmodel':'wikitext','title':title,'ns':1 if ':' in title else 0,'pageid':73,'lastrevid':revision,'protection':[{}] if title=='Protetta' else []}
            if title=='Nuova':p={'contentmodel':'wikitext','title':title,'ns':0,'missing':True}
            return self.reply({'query':{'pages':[p]}},'auth')
        if q.get('list')==['recentchanges']: return self.reply({'query':{'recentchanges':[]}},'auth')
        assert q['action']==['query'] and q['assert']==['user'] and self.headers['Cookie']=='session=auth'
        page=dict(ns=0,title='Caffè',fullurl='https://example.org/Caffe',revisions=[dict(slots=dict(main=dict(content='è'*12000+'Fine')))])
        obj={'query':{'pages':[page]}}
        if q.get('titles')==['Privata']: obj={'error':{'code':'readapidenied'}}
        if q.get('gsrsearch')==['zero']: obj={'batchcomplete':True}
        self.reply(obj,'auth')
token='a'*64
def check(status,method='ping',params=None,headers=None,notification=False):
    data={'jsonrpc':'2.0','method':method,'params':params or {}}
    if not notification: data['id']=1
    if headers is None: headers={'Authorization':'Bearer '+token}
    req=web.Request(url,json.dumps(data).encode(),{'Content-Type':'application/json',**headers})
    try: resp=web.urlopen(req,timeout=4)
    except urllib.error.HTTPError as e: resp=e
    assert resp.status==status,(resp.status,resp.read())
    return json.loads(resp.read() or '{}')
with tempfile.TemporaryDirectory() as temp, http.server.HTTPServer(('127.0.0.1',0),Wiki) as mock:
    cert=temp+'/test.pem'
    key=temp+'/test.key'
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-sha256','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=IP:127.0.0.1','-keyout',key,'-out',cert],check=True,stderr=subprocess.DEVNULL)
    ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(cert,key)
    ctx.set_alpn_protocols(['h2','http/1.1'])
    mock.socket=ctx.wrap_socket(mock.socket,server_side=True)
    threading.Thread(target=mock.serve_forever,daemon=True).start()
    root=pathlib.Path(temp)
    src=pathlib.Path(__file__).resolve().parents[1]/'src'
    shutil.copytree(src,root,dirs_exist_ok=True)
    (root/'config.php').write_text("""<?php return ['endpoint'=>'https://wiki.example.org/mcp/index.php','origin_host'=>'origin.example.org','enabled'=>false,'trust_managed_proxy' => false,'api'=>'https://wiki.example.org/api.php','bot_user'=>'ExampleBot@MCP','bot_password' => '','mode'=>'oauth','token_sha256' => ''];""")
    file=root/'index.php'
    fake=f"https://127.0.0.1:{mock.server_port}/api.php"
    assert '$form=' in file.read_text()
    file.write_text(file.read_text().replace('$form=',f"$api='{fake}'; $form=").replace('$ch=curl_init();',f"$api='{fake}'; $ch=curl_init(); curl_setopt($ch,CURLOPT_NOPROXY,'127.0.0.1'); curl_setopt($ch,CURLOPT_CAINFO,'{cert}');" ).replace("$cfg=require", "if (isset($_SERVER['HTTP_TEST_TLS'])) $_SERVER['HTTPS']='on'; $cfg=require"))
    cfg=root/'config.php'
    base=cfg.read_text().replace("'oauth'","'bearer'").replace('false','true',1).replace("bot_user' => ''","bot_user' => 'ExampleBot@MCP'").replace("bot_password' => ''","bot_password' => 'mock'").replace("token_sha256' => ''","token_sha256' => '"+hashlib.sha256(token.encode()).hexdigest()+"'")
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        addr='127.0.0.1:'+str(sock.getsockname()[1])
    url='http://'+addr+'/'
    proc=subprocess.Popen([os.getenv('PHP_BIN','php'),'-S',addr,'-t',temp],stderr=subprocess.DEVNULL)
    try:
        time.sleep(.4)
        check(503)
        cfg.write_text(base)
        check(403)
        check(200,headers={'Host':'wiki.example.org','Test-TLS':'1','Authorization':'Bearer '+token})
        check(403,headers={'Host':'wiki.example.org','X-Forwarded-Proto':'https','Authorization':'Bearer '+token})
        cfg.write_text(base.replace("managed_proxy' => false","managed_proxy' => true"))
        check(503)
        cfg.write_text(base)
        secret='c'*64
        (root/'proxy-key.php').write_text("<?php return '"+hashlib.sha256(secret.encode()).hexdigest()+"';")
        av={'Host':'origin.example.org','X-Forwarded-Proto':'https'}
        proxy={**av,'X-MCP-Proxy-Key':secret}
        check(403,headers=proxy)
        base=base.replace("managed_proxy' => false","managed_proxy' => true")
        cfg.write_text(base)
        check(403,headers=av)
        check(403,headers={**av,'Authorization':'Bearer '+token})
        check(403,headers={**av,'X-Proxy-Secret':secret})
        check(403,headers={**proxy,'X-MCP-Proxy-Key':'a'*64})
        check(403,headers={**proxy,'X-MCP-Proxy-Key':secret+', '+secret})
        check(403,headers={**proxy,'Host':'other.example.org'})
        check(403,headers={**proxy,'X-Forwarded-Proto':'http'})
        check(403,headers={**proxy,'X-Forwarded-Proto':'https, http'})
        check(403,headers={**proxy,'X-Forwarded-Proto':''})
        original=check
        def check(*args,headers=None,**kw):
            if headers is None: headers={'Authorization':'Bearer '+token}
            return original(*args,headers={**proxy,**headers},**kw)
        check(401,headers={})
        check(401,headers={'Authorization':'Bearer '+'b'*64})
        check(403,headers={'Origin':'https://example.net'})
        assert check(200,'initialize',{'protocolVersion':'2025-06-18'})['result']['protocolVersion']=='2025-06-18'
        check(202,'notifications/initialized',notification=True)
        assert len(check(200,'tools/list')['result']['tools'])==14
        def call(name,**args):return check(200,'tools/call',dict(name=name,arguments=args))
        assert call('search',query='Caffè')['result']['structuredContent']['results'][0]['title']=='Caffè'
        assert call('search',query='zero')['result']['structuredContent']['results']==[]
        assert call('fetch',id='Caffè',part=2)['result']['structuredContent']['text']=='Fine'
        assert call('fetch',id='Privata')['result']['isError']
        assert call('fetch',id='A|B')['error']['code']==-32602
        assert call('edit',id='A')['error']['code']==-32602
        def good(name,**kw):
            out=call(name,**kw)
            assert 'structuredContent' in out['result'],out
            return out['result']['structuredContent']
        def bad(name,**kw):
            out=call(name,**kw)
            assert 'error' in out or out['result'].get('isError'),out
        good('get-page-history',title='Caffè')
        good('get-categories',title='Caffè')
        good('get-recent-changes')
        bad('delete-page')
        assert 'delete-page' not in good('check-permissions')['enabledTools']
        base=base.replace("return [","return ['allow_delete'=>true,'allow_restore'=>true,'allow_write'=>true,'allow_upload'=>true,")
        cfg.write_text(base)
        assert good('check-permissions')['deleteRight']
        assert len(check(200,'tools/list')['result']['tools'])==22
        cursor=good('list-pages',limit=1)['nextCursor']
        assert good('list-pages',limit=1,cursor=cursor)['nextCursor'] is None
        bad('list-pages',limit=1,cursor=cursor+'X')
        bad('list-pages',limit=1,cursor=cursor,prefix='A')
        bad('list-pages',limit=51)
        bad('list-pages',namespace=-1)
        good('list-categories')
        good('get-category-members',category='Categoria:Test')
        bad('get-category-members',category='A|B')
        good('get-backlinks',title='Caffè')
        good('get-orphan-pages')
        good('get-broken-links')
        assert good('get-broken-links',title='Caffè')['items']==[{'title':'Assente','ns':0}]
        good('get-file',filename='A.pdf')
        bad('get-file',filename='A.pdf',dataPart=1)
        preview=good('compare-revisions',title='Caffè',fromRevision=4)
        assert '- prima' in preview['diff']
        assert 'restorePreview' not in good('compare-revisions',title='Home',fromRevision=4)
        assert 'restorePreview' not in good('compare-revisions',title='Protetta',fromRevision=4)
        restore=dict(**preview['restorePreview'],reason='test',confirmed=True)
        for key,value in [('confirmed',False),('targetRevision',3),('ticket','1234567890.'+'a'*64),('title','Diverso')]:
            bad('restore-revision',**{**restore,key:value})
        revision=9
        bad('restore-revision',**restore)
        revision=8
        good('restore-revision',**restore)
        arg=dict(title='Caffè',revision=8,reason='test')
        good('create-page',title='Nuova',reason='test',text='Test')
        bad('create-page',title='Caffè',reason='test',text='Test')
        good('update-page',**arg,text='Nuovo')
        good('append-page',**arg,text='Altro')
        good('move-page',**arg,destination='Nuova')
        bad('move-page',**arg,destination='Home')
        good('upload-file',filename='Verifica.pdf',base64='JVBERi0xLjU=',reason='test')
        bad('upload-file',filename='Verifica.php',base64='JVBERi0xLjU=',reason='test')
        for title in ['Home','Protetta','File:Nome','Nuova','A|B']:
            bad('prepare-delete',title=title,reason='test')
        allowed=False
        assert not good('check-permissions')['deleteRight']
        bad('prepare-delete',title='Caffè',reason='test')
        allowed=True
        preview=good('prepare-delete',title='Caffè',reason='test')
        confirm=dict(**arg,ticket=preview['ticket'],confirmed=True)
        for key,val in [('reason','altro'),('title','Diverso'),('confirmed',False),('ticket','1000000000.'+'a'*64)]:
            bad('delete-page',**{**confirm,key:val})
        bad('delete-page',**arg,ticket=preview['ticket'])
        import hmac
        expiry=int(time.time())-1
        snapshot={k:preview[k] for k in ['title','pageid','revision','reason']}
        key=hmac.digest(b'mock',b'wiki-mcp/delete/v1','sha256')
        data=json.dumps([snapshot,expiry],ensure_ascii=False,separators=(',',':')).encode()
        expired=str(expiry)+'.'+hmac.digest(key,data,'sha256').hex()
        bad('delete-page',**{**confirm,'ticket':expired})
        revision=9
        bad('delete-page',**confirm)
        bad('append-page',**arg,text='altro')
        revision=8
        assert not deletes
        good('delete-page',**confirm)
        assert deletes==[73]
        cfg.write_text(base.replace("'mock'","'wrong'"))
        assert 'rejected' in call('fetch',id='Caffè')['result']['content'][0]['text']
        print('PHP, proxy and 22 MCP tools passed')
    finally:
        proc.terminate()
        proc.wait()
        mock.shutdown()
