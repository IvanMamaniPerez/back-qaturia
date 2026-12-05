<?php

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('the local Jev bridge forwards concurrent HTTP calls over a private Unix socket and cleans up', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Unix bridge requires pcntl.');
    }
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    expect($listener)->not->toBeFalse($errorMessage);
    $address = stream_socket_get_name($listener, false);
    $port = substr($address, strrpos($address, ':') + 1);
    fclose($listener);
    $socket = sys_get_temp_dir().'/jev-'.Str::uuid().'.sock';
    $upstream = new Process([PHP_BINARY, '-r', <<<'CODE'
$s = stream_socket_server("tcp://127.0.0.1:".$argv[1]);
echo "ready\n";
for ($i = 0; $i < 2; $i++) {
    $client = stream_socket_accept($s, 10);
    while (($line = fgets($client)) !== "\r\n" && $line !== false) {}
    fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK");
    fclose($client);
}
CODE, $port], base_path(), null, null, 20);
    $bridge = new Process([PHP_BINARY, 'artisan', 'commercial:jev-bridge', '--socket='.$socket, '--port='.$port, '--no-interaction'], base_path(), null, null, 20);
    try {
        $upstream->start();
        $upstream->waitUntil(fn ($type, $output): bool => str_contains($output, 'ready'));
        $bridge->start();
        $bridge->waitUntil(fn ($type, $output): bool => str_contains($output, 'JEV bridge ready'));
        $clients = [];
        foreach ([1, 2] as $number) {
            $client = stream_socket_client('unix://'.$socket);
            stream_set_timeout($client, 10);
            fwrite($client, "GET /health HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $clients[] = $client;
        }
        foreach ($clients as $client) {
            expect(stream_get_contents($client))->toEndWith("\r\n\r\nOK");
            fclose($client);
        }
        $upstream->wait();
        expect($upstream->isSuccessful())->toBeTrue($upstream->getErrorOutput());
        $bridge->stop(3, SIGTERM);
        expect(file_exists($socket))->toBeFalse();
    } finally {
        $bridge->stop();
        $upstream->stop();
        if (file_exists($socket)) {
            unlink($socket);
        }
    }
});
