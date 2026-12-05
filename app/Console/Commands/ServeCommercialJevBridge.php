<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ServeCommercialJevBridge extends Command
{
    protected $signature = 'commercial:jev-bridge {--socket= : Unix socket shared with Docker} {--port=8090 : Local Laya port}';

    protected $description = 'Bridge Docker to a loopback-only Laya server without exposing a network listener';

    public function handle(): int
    {
        if (! function_exists('pcntl_fork')) {
            $this->error('JEV_BRIDGE_REQUIRES_PCNTL');

            return self::FAILURE;
        }
        $socket = $this->option('socket') ?: storage_path('app/private/jev/systemone.sock');
        $port = filter_var($this->option('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false || strlen($socket) > 100 || file_exists($socket)) {
            $this->error('JEV_BRIDGE_INVALID_PORT_OR_SOCKET_EXISTS');

            return self::FAILURE;
        }
        File::ensureDirectoryExists(dirname($socket), 0700);
        $server = @stream_socket_server('unix://'.$socket, $errorCode, $errorMessage);
        if ($server === false) {
            $this->error('JEV_BRIDGE_BIND_FAILED');

            return self::FAILURE;
        }
        chmod($socket, 0600);
        pcntl_async_signals(true);
        pcntl_signal(SIGCHLD, SIG_IGN);
        $running = true;
        $stop = function () use (&$running): void {
            $running = false;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        $this->info('JEV bridge ready: '.$socket.' -> 127.0.0.1:'.$port);
        try {
            while ($running) {
                $client = @stream_socket_accept($server, 1);
                if ($client === false) {
                    continue;
                }
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($server);
                    pcntl_signal(SIGTERM, SIG_DFL);
                    pcntl_signal(SIGINT, SIG_DFL);
                    $target = @stream_socket_client('tcp://127.0.0.1:'.$port, $errorCode, $errorMessage, 2);
                    if ($target === false) {
                        fclose($client);
                        exit(self::FAILURE);
                    }
                    $this->forward($client, $target);
                    fclose($client);
                    fclose($target);
                    exit(self::SUCCESS);
                }
                fclose($client);
                if ($pid === -1) {
                    $this->warn('JEV_BRIDGE_FORK_FAILED');
                }
            }
        } finally {
            fclose($server);
            unlink($socket);
        }

        return self::SUCCESS;
    }

    /**
     * @param  resource  $client
     * @param  resource  $target
     */
    private function forward(mixed $client, mixed $target): void
    {
        stream_set_timeout($client, 20);
        stream_set_timeout($target, 20);
        while (true) {
            $read = [$client, $target];
            $write = $except = [];
            if (@stream_select($read, $write, $except, 20) < 1) {
                return;
            }
            foreach ($read as $source) {
                $bytes = fread($source, 65536);
                if ($bytes === false || $bytes === '') {
                    return;
                }
                $destination = $source === $client ? $target : $client;
                while ($bytes !== '') {
                    $written = @fwrite($destination, $bytes);
                    if ($written === false || $written === 0) {
                        return;
                    }
                    $bytes = substr($bytes, $written);
                }
            }
        }
    }
}
