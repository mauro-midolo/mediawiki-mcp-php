<?php
// Use isolated temporary keys.
$dir=sys_get_temp_dir().'/wiki-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
copy(__DIR__.'/../src/auth.php',$dir.'/auth.php');
require $dir.'/auth.php';
try {
    $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
    file_put_contents($dir.'/issuer.pem',openssl_pkey_get_details($key)['key']);
    $cfg=['issuer'=>'https://issuer.example/','subject'=>'owner','client_id'=>'client'];
    $claims=['iss'=>$cfg['issuer'],'sub'=>'owner','aud'=>'resource','azp'=>'client','exp'=>time()+60,'iat'=>time(),'scope'=>'wiki:read'];
    $enc=fn($s)=>rtrim(strtr(base64_encode($s),'+/','-_'),'=');
    foreach ([[],['iss'=>'other'],['sub'=>'other'],['aud'=>'other'],['azp'=>'other'],['exp'=>time()-1],['scope'=>'other'],['nbf'=>time()+120]] as $change) {
        $body=$enc('{"alg":"RS256"}').'.'.$enc(json_encode($change+$claims));
        openssl_sign($body,$sig,$key,OPENSSL_ALGO_SHA256);
        if (privateWikiAccess($body.'.'.$enc($sig),$cfg,'resource')!==(!$change)) throw new Exception('JWT failure');
        if (privateWikiAccess($body.'.'.$enc('bad'),$cfg,'resource')) throw new Exception('Signature failure');
    }
    echo "OAuth checks passed\n";
} finally {
    unlink($dir.'/auth.php'); unlink($dir.'/issuer.pem'); rmdir($dir);
}
