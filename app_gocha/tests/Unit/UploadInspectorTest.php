<?php

namespace Tests\Unit;

use App\Services\Business\Extraction\InvalidUploadException;
use App\Services\Business\Extraction\UploadInspector;
use Tests\TestCase;

/**
 * The PDF page count of AI draft uploads (3-05): linear-time byte scan with
 * no regular expressions, failing closed whenever the count is not certain,
 * and the optional pdfinfo/qpdf tool as the authority when configured.
 */
class UploadInspectorTest extends TestCase
{
    private ?string $toolDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gocha.business_extraction.pdfinfo_path' => null]);
    }

    protected function tearDown(): void
    {
        if ($this->toolDir !== null) {
            array_map('unlink', glob($this->toolDir.'/*') ?: []);
            @rmdir($this->toolDir);
        }
        parent::tearDown();
    }

    /**
     * A PDF with the given object dictionaries as objects 3.., a page tree
     * root claiming $count pages, and $extra before the trailer.
     *
     * @param  list<string>  $objects
     */
    private static function pdf(array $objects, int|string $count, string $extra = ''): string
    {
        $body = "%PDF-1.5\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $body .= "2 0 obj\n<< /Type /Pages /Kids [] /Count {$count} >>\nendobj\n";
        foreach ($objects as $i => $object) {
            $body .= (3 + $i)." 0 obj\n{$object}\nendobj\n";
        }

        return $body.$extra."trailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }

    private static function page(): string
    {
        return '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>';
    }

    /** An object stream with the given objects, compressed unless another filter is given. */
    private static function objectStream(string $objects, string $filter = '/FlateDecode', ?string $data = null): string
    {
        $data ??= $filter === '' ? $objects : gzcompress($objects);
        $filterEntry = $filter === '' ? '' : " /Filter {$filter}";

        return "<< /Type /ObjStm /N 1 /First 4{$filterEntry} /Length ".strlen($data)." >>\nstream\n{$data}\nendstream";
    }

    private function pages(string $bytes): int
    {
        return (new UploadInspector)->countPdfPages($bytes);
    }

    private function assertRefused(string $bytes, string $reason, int $maxPages = 10): void
    {
        try {
            (new UploadInspector)->inspect($bytes, $maxPages, 40_000_000);
            $this->fail("Expected the file to be refused ({$reason}).");
        } catch (InvalidUploadException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    private function fakeTool(string $name, string $script): string
    {
        $this->toolDir ??= sys_get_temp_dir().'/gocha-tool-'.bin2hex(random_bytes(4));
        @mkdir($this->toolDir);
        $path = $this->toolDir.'/'.$name;
        file_put_contents($path, "#!/bin/sh\n".$script."\n");
        chmod($path, 0755);

        return $path;
    }

    public function test_plain_and_compressed_page_trees_are_counted(): void
    {
        $this->assertSame(3, $this->pages(self::pdf([self::page(), self::page(), self::page()], 3)));

        // Pages and the page tree inside a FlateDecode object stream, also as a one-element filter array.
        $inside = '<< /Type /Pages /Kids [4 0 R 5 0 R] /Count 2 >> '.self::page().' '.self::page();
        $compressed = "%PDF-1.5\n7 0 obj\n".self::objectStream($inside)."\nendobj\n%%EOF";
        $this->assertSame(2, $this->pages($compressed));
        $this->assertSame(2, $this->pages(str_replace('/Filter /FlateDecode', '/Filter [ /FlateDecode ]', $compressed)));

        // An unfiltered object stream is plain text in the file.
        $this->assertSame(2, $this->pages(self::pdf([self::objectStream(self::page().' '.self::page(), '')], 2)));

        // An escaped name that cannot steer the count is fine.
        $this->assertSame(1, $this->pages(self::pdf(['<< /Type /Page /Resources << /Font << /F#31 9 0 R >> >> >>'], 1)));
    }

    public function test_a_10_mb_pdf_of_angle_brackets_is_refused_fast(): void
    {
        $inspector = new UploadInspector;
        $size = 10 * 1024 * 1024;
        $inputs = [
            'angle brackets' => '%PDF-1.4'.str_repeat('<<', intdiv($size, 2)),
            'page tree nodes' => '%PDF-1.4'.str_repeat('<< /Type /Pages ', intdiv($size, 16)),
            'escapes' => '%PDF-1.4'.str_repeat('/T#', intdiv($size, 3)),
            'object streams' => '%PDF-1.4'.str_repeat("<< /Type /ObjStm >>\nstream\n", intdiv($size, 28)),
            'page objects' => '%PDF-1.4'.str_repeat('/Type/Page ', intdiv($size, 11)),
        ];

        foreach ($inputs as $label => $bytes) {
            $started = microtime(true);
            $this->assertSame(0, $inspector->countPdfPages($bytes), $label);
            $this->assertRefused($bytes, InvalidUploadException::PDF_UNREADABLE);
            // Generous for CI; the old regex took minutes on the first input.
            $elapsed = microtime(true) - $started;
            $this->assertLessThan(2.0, $elapsed, $label.' took too long');
        }
    }

    public function test_name_escapes_in_steering_names_are_refused(): void
    {
        $pages = [self::page(), self::page()];
        $this->assertSame(2, $this->pages(self::pdf($pages, 2)));

        // `/P#61ge` is `/Page`, `/Ty#70e` is `/Type`: a parser sees pages the plain scan would not.
        $this->assertSame(0, $this->pages(self::pdf([self::page(), '<< /Type /P#61ge /Parent 2 0 R >>'], 1)));
        $this->assertSame(0, $this->pages(self::pdf([self::page(), '<< /Ty#70e /Page /Parent 2 0 R >>'], 1)));
        $this->assertSame(0, $this->pages(str_replace('/Count 2', '/C#6funt 2', self::pdf($pages, 2))));
        $this->assertSame(0, $this->pages(self::pdf([self::objectStream(self::page(), '/Fl#61teDecode')], 1)));
        $this->assertRefused(self::pdf([self::page(), '<< /Type /P#61ge >>'], 1), InvalidUploadException::PDF_UNREADABLE);
    }

    public function test_object_streams_that_cannot_be_read_with_certainty_are_refused(): void
    {
        $hidden = str_repeat(self::page().' ', 11);

        // Another filter (here ASCIIHex) would hide eleven pages from the scan.
        $this->assertSame(0, $this->pages(self::pdf([self::page(), self::objectStream($hidden, '/ASCIIHexDecode', bin2hex($hidden).'>')], 1)));
        // Data that inflates, under another declared filter: not trusted either.
        $this->assertSame(0, $this->pages(self::pdf([self::objectStream(self::page(), '/LZWDecode', gzcompress(self::page()))], 1)));
        // A filter chain, decode parameters (predictors), corrupt data.
        $this->assertSame(0, $this->pages(self::pdf([self::page(), self::objectStream($hidden, '[/ASCIIHexDecode /FlateDecode]', bin2hex(gzcompress($hidden)).'>')], 1)));
        $this->assertSame(0, $this->pages(self::pdf([self::page(), str_replace('/N 1', '/N 1 /DecodeParms << /Predictor 12 >>', self::objectStream($hidden))], 1)));
        $this->assertSame(0, $this->pages(self::pdf([self::page(), self::objectStream($hidden, '/FlateDecode', 'not zlib data')], 1)));

        // Over the per-stream size cap once inflated.
        $big = self::page().str_repeat(' ', UploadInspector::OBJSTM_MAX_BYTES);
        $this->assertSame(0, $this->pages(self::pdf([self::objectStream($big)], 1)));
        $this->assertSame(1, $this->pages(self::pdf([self::objectStream(self::page().str_repeat(' ', UploadInspector::OBJSTM_MAX_BYTES - 200))], 1)));
    }

    public function test_more_object_streams_than_the_cap_are_refused(): void
    {
        $empty = self::objectStream('<< /Producer (menu) >>');
        $atCap = array_fill(0, UploadInspector::OBJSTM_MAX_STREAMS, $empty);
        $this->assertSame(1, $this->pages(self::pdf(array_merge([self::page()], $atCap), 1)));
        $this->assertSame(0, $this->pages(self::pdf(array_merge([self::page()], $atCap, [$empty]), 1)));
    }

    public function test_the_page_objects_must_agree_with_the_page_tree(): void
    {
        // The review's bypass: the tree claims 12 pages that are hidden, and a
        // comment holds one literal `/Type /Page`. The old count said 1.
        $this->assertSame(0, $this->pages(self::pdf([], 12, "% /Type /Page\n")));
        $this->assertRefused(self::pdf([], 12, "% /Type /Page\n"), InvalidUploadException::PDF_UNREADABLE);

        // A stray literal next to real pages makes the counts disagree.
        $this->assertSame(0, $this->pages(self::pdf([self::page(), self::page()], 2, "% /Type /Page\n")));
        $this->assertSame(0, $this->pages(self::pdf([self::page(), self::page()], 3)));
        // No page tree, a reference for /Count, two /Count, a comment as the /Type value.
        $this->assertSame(0, $this->pages("%PDF-1.4\n1 0 obj\n".self::page()."\nendobj\n%%EOF"));
        $this->assertSame(0, $this->pages(self::pdf([self::page()], '9 0 R')));
        $this->assertSame(0, $this->pages(self::pdf([self::page()], '1 /Count 1')));
        $this->assertSame(0, $this->pages(self::pdf([self::page(), "<< /Type %x\n/Page >>"], 1)));
        $this->assertSame(0, $this->pages(self::pdf([self::page(), '<< /Type 9 0 R >>'], 1)));
        $this->assertSame(0, $this->pages("%PDF-1.4\nnothing here\n%%EOF"));
    }

    public function test_pdf_size_cap_and_encryption(): void
    {
        $this->assertRefused(self::pdf([self::page()], 1).str_repeat('%', UploadInspector::MAX_SCAN_BYTES), InvalidUploadException::PDF_TOO_LARGE);
        try {
            (new UploadInspector)->inspect(self::pdf([self::page()], 1).str_repeat('%', 1024), 10, 40_000_000, 1024);
            $this->fail('Expected the size cap.');
        } catch (InvalidUploadException $e) {
            $this->assertSame(InvalidUploadException::PDF_TOO_LARGE, $e->reason);
        }
        $this->assertRefused(self::pdf([self::page()], 1, "<< /Encrypt 9 0 R >>\n"), InvalidUploadException::ENCRYPTED);
    }

    public function test_a_configured_pdfinfo_is_the_authority(): void
    {
        $garbage = "%PDF-1.4\nnot countable by the scan\n%%EOF";
        $this->assertRefused($garbage, InvalidUploadException::PDF_UNREADABLE);

        config(['gocha.business_extraction.pdfinfo_path' => $this->fakeTool('pdfinfo', 'printf "Title:          menu\nPages:          3\nEncrypted:      no\n"')]);
        $this->assertSame(3, (new UploadInspector)->inspect($garbage, 10, 40_000_000)['pages']);

        config(['gocha.business_extraction.pdfinfo_path' => $this->fakeTool('pdfinfo-many', 'printf "Pages:          12\n"')]);
        $this->assertRefused(self::pdf([self::page()], 1), InvalidUploadException::TOO_MANY_PAGES);

        // A title that injects a second `Pages:` line, an encrypted file, a failing or silent tool: refused.
        config(['gocha.business_extraction.pdfinfo_path' => $this->fakeTool('pdfinfo-inject', 'printf "Title: x\nPages: 1\nPages:          12\n"')]);
        $this->assertRefused(self::pdf([self::page()], 1), InvalidUploadException::PDF_UNREADABLE);
        config(['gocha.business_extraction.pdfinfo_path' => $this->fakeTool('pdfinfo-enc', 'printf "Pages:          1\nEncrypted:      yes (print:no)\n"')]);
        $this->assertRefused(self::pdf([self::page()], 1), InvalidUploadException::PDF_UNREADABLE);
        config(['gocha.business_extraction.pdfinfo_path' => $this->fakeTool('pdfinfo-fail', 'echo "Syntax Error" >&2; exit 1')]);
        $this->assertRefused(self::pdf([self::page()], 1), InvalidUploadException::PDF_UNREADABLE);
        config(['gocha.business_extraction.pdfinfo_path' => $this->fakeTool('pdfinfo-empty', 'exit 0')]);
        $this->assertRefused(self::pdf([self::page()], 1), InvalidUploadException::PDF_UNREADABLE);

        // qpdf prints the number only. The file it reads is a temporary copy, removed afterwards.
        config(['gocha.business_extraction.pdfinfo_path' => $this->fakeTool('qpdf', 'test "$1" = "--show-npages" && test -f "$2" && echo "$2" > '.escapeshellarg(($this->toolDir ?? '').'/seen').' && echo 4')]);
        $this->assertSame(4, (new UploadInspector)->inspect($garbage, 10, 40_000_000)['pages']);
        $this->assertFileDoesNotExist(trim((string) file_get_contents($this->toolDir.'/seen')));

        // A path that is not an executable file: the byte scan.
        config(['gocha.business_extraction.pdfinfo_path' => '/nonexistent/pdfinfo']);
        $this->assertSame(1, (new UploadInspector)->inspect(self::pdf([self::page()], 1), 10, 40_000_000)['pages']);
    }
}
