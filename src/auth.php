<?php
declare(strict_types=1);
// Only accept signed access tokens from a pinned, dedicated OAuth provider.
function privateWikiAccess(string $jwt,array $cfg,string $resource): bool {
    if (strlen($jwt)>12000 || !preg_match('/^([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)$/D',$jwt,$m)) return false;
    $decode=static fn($s)=>base64_decode(strtr($s,'-_','+/'),true);
    $header=json_decode((string)$decode($m[1]),true,12);
    if (($header['alg']??null)!=='RS256' || isset($header['crit'])) return false;
    $pem=@file_get_contents(__DIR__.'/issuer.pem');
    if (!$pem || !($key=@openssl_pkey_get_public($pem))) return false;
    $info=openssl_pkey_get_details($key);
    if ($info['type']!==OPENSSL_KEYTYPE_RSA || $info['bits']<2048) return false;
    $sig=$decode($m[3]);
    if (!$sig || openssl_verify($m[1].'.'.$m[2],$sig,$key,OPENSSL_ALGO_SHA256)!==1) return false;
    $p=json_decode((string)$decode($m[2]),true,16);
    $now=time();
    return is_array($p) && ($p['iss']??null)===$cfg['issuer']
        && ($p['sub']??null)===$cfg['subject']
        && ($p['azp']??$p['client_id']??null)===$cfg['client_id']
        && in_array($resource,(array)($p['aud']??[]),true)
        && is_int($p['exp']??null) && $p['exp']>$now
        && is_int($p['iat']??null) && $p['iat']<=$now+30
        && (!array_key_exists('nbf',$p) || (is_int($p['nbf']) && $p['nbf']<=$now))
        && is_string($p['scope']??null) && in_array('wiki:read',explode(' ',$p['scope']),true);
}
