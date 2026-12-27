<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

class UploadScanner
{
    public function file(#[\SensitiveParameter] string $path): void
    {
        $stream = @fopen($path, 'rb');
        if (! $stream) {
            $this->reject('unreadable');
        }
        try {
            $this->check($stream);
        } finally {
            fclose($stream);
        }
    }

    public function bytes(#[\SensitiveParameter] string $bytes): void
    {
        $this->check($bytes);
    }

    // ClamAV CLI reads stdin. No shell, client filename, or captured output.
    private function check(#[\SensitiveParameter] mixed $input): void
    {
        $binary = config('nexo.scanner');
        if (! $binary) {
            if (app()->environment('local', 'testing') && ! app()->isProduction()) {
                return;
            }
            $this->reject('missing');
        }
        try {
            $code = $this->scan($binary, $input);
        } catch (Throwable) {
            $this->reject('unavailable');
        }
        if ($code !== 0) {
            $this->reject($code === 1 ? 'detected' : 'unavailable');
        }
    }

    protected function scan(string $binary, #[\SensitiveParameter] mixed $input): int
    {
        if (! is_file($binary) || ! is_executable($binary) || ! preg_match('~^(?:/|[a-zA-Z]:[\\\\/])~', $binary)) {
            return 2;
        }
        $process = new Process([$binary, '--no-summary', '--max-filesize=100M', '--max-scansize=200M', '--alert-exceeds-max=yes', '-'], null, null, $input, 30);
        $process->disableOutput();

        return $process->run();
    }

    private function reject(string $reason): never
    {
        Log::warning('nexo.upload.rejected', ['reason' => $reason]);
        abort($reason === 'detected' ? 422 : 503, $reason === 'detected' ? 'Arquivo bloqueado pela verificação de segurança.' : 'Verificação de arquivos indisponível. Tente novamente mais tarde.');
    }
}
