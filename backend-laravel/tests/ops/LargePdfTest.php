<?php

namespace Tests\Ops;

use App\Services\Nexo;
use App\Services\TemplateMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class LargePdfTest extends TestCase
{
    public function test_pdf_at_decimal_limit_and_one_byte_over(): void
    {
        $n = new Nexo('alpha');
        Http::preventStrayRequests();
        Http::fake();
        $start = hrtime(true);
        $file = tmpfile();
        $path = stream_get_meta_data($file)['uri'];
        try {
            $tail = "startxref\n0\n%%EOF\n";
            fwrite($file, "%PDF-1.4\n");
            $block = str_repeat(' ', 524288);
            while (($remaining = 100000000 - strlen($tail) - ftell($file)) > 0) {
                $this->assertGreaterThan(0, fwrite($file, $block, min(strlen($block), $remaining)));
            }
            fwrite($file, $tail);
            fflush($file);
            $upload = new UploadedFile($path, 'limite.pdf', 'application/pdf', null, true);
            $meta = TemplateMedia::store($n, $upload, 'DOCUMENT', 'owner');
            $row = TemplateMedia::get($n, $meta['token'], 'DOCUMENT');
            $stream = TemplateMedia::stream($n, $row);
            $this->assertSame(100000000, fstat($stream)['size']);
            $this->assertSame(hash_file('sha256', $path), hash_file('sha256', stream_get_meta_data($stream)['uri']));
            fclose($stream);
            fwrite($file, ' ');
            fflush($file);
            clearstatcache(true, $path);
            try {
                TemplateMedia::store($n, new UploadedFile($path, 'grande.pdf', null, null, true), 'DOCUMENT', 'owner');
                $this->fail();
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
            $this->assertSame(191, $n->table('template_parts')->count());
            Http::assertNothingSent();
            if (getenv('NEXO_FILE_METRICS') === '1') {
                fwrite(STDERR, 'PDF roundtrip ms='.round((hrtime(true) - $start) / 1e6).' peak_bytes='.memory_get_peak_usage(true).PHP_EOL);
            }
        } finally {
            fclose($file);
        }
    }
}
