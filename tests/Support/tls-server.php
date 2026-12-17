<?php

/*
 * Minimal HTTPS server for transport tests: php tls-server.php <cert.pem> <key.pem> <portfile>
 * Answers /api.php with a small JSON document and /redirect with a 302.
 */

declare(strict_types=1);

[$_, $cert, $key, $portFile] = $argv;
$ctx = stream_context_create(['ssl' => ['local_cert' => $cert, 'local_pk' => $key, 'verify_peer' => false]]);
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($server === false) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
file_put_contents($portFile, (string)substr((string)$name, strrpos((string)$name, ':') + 1));
$deadline = time() + 60;
while (time() < $deadline) {
    $conn = @stream_socket_accept($server, 5);
    if ($conn === false) {
        continue;
    }
    stream_set_timeout($conn, 5);
    $request = '';
    while (!str_contains($request, "\r\n\r\n") && ($line = fgets($conn)) !== false) {
        $request .= $line;
    }
    if (preg_match('/Content-Length:\s*(\d+)/i', $request, $m) && (int)$m[1] > 0) {
        fread($conn, (int)$m[1]);
    }
    $path = explode(' ', $request)[1] ?? '/';
    if (str_starts_with($path, '/redirect')) {
        $response = "HTTP/1.1 302 Found\r\nLocation: https://elsewhere.example/\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    } elseif (str_starts_with($path, '/stop')) {
        fclose($conn);
        break;
    } else {
        $body = '{"batchcomplete":true,"query":{"general":{"generator":"MediaWiki 1.43.1","mainpage":"Home"}}}';
        $response = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    }
    @fwrite($conn, $response);
    @fclose($conn);
}
