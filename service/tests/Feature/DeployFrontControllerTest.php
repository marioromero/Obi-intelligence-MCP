<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class DeployFrontControllerTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tempDirs = [];
        parent::tearDown();
    }

    public function test_rendered_front_controller_serves_health_for_existing_synthetic_app(): void
    {
        $base = $this->tempDir();
        $appRoot = $base.'/synthetic-app';
        $docRoot = $base.'/docroot';
        mkdir($docRoot, 0700, true);
        $this->makeSyntheticApp($appRoot);

        $index = $docRoot.'/index.php';
        file_put_contents($index, $this->renderTemplate($appRoot));

        $result = $this->runFrontController($index, '/health');

        $this->assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        $this->assertSame('{"status":"ok"}', trim($result->getOutput()));
        $this->assertSame(200, $this->statusFrom($result->getErrorOutput()));
    }

    public function test_rendered_front_controller_rejects_missing_root_without_leaking_path(): void
    {
        $base = $this->tempDir();
        $docRoot = $base.'/docroot';
        mkdir($docRoot, 0700, true);
        $missingRoot = $base.'/missing-private-root-do-not-leak';

        $index = $docRoot.'/index.php';
        file_put_contents($index, $this->renderTemplate($missingRoot));

        $result = $this->runFrontController($index, '/health');
        $combined = $result->getOutput().$result->getErrorOutput();

        $this->assertSame(500, $this->statusFrom($result->getErrorOutput()));
        $this->assertSame(
            '{"error":{"code":"INTERNAL_ERROR","message":"Service unavailable"}}',
            trim($result->getOutput()),
        );
        $this->assertStringNotContainsString($missingRoot, $combined);
        $this->assertStringNotContainsString('__OBI_APP_ROOT__', $combined);
    }

    public function test_unrendered_front_controller_fails_closed_without_leaking_placeholder(): void
    {
        $base = $this->tempDir();
        $docRoot = $base.'/docroot';
        mkdir($docRoot, 0700, true);

        $index = $docRoot.'/index.php';
        file_put_contents($index, file_get_contents(base_path('deploy/cpanel/index.php.template')));

        $result = $this->runFrontController($index, '/health');
        $combined = $result->getOutput().$result->getErrorOutput();

        $this->assertSame(500, $this->statusFrom($result->getErrorOutput()));
        $this->assertSame(
            '{"error":{"code":"INTERNAL_ERROR","message":"Service unavailable"}}',
            trim($result->getOutput()),
        );
        $this->assertStringNotContainsString('__OBI_APP_ROOT__', $combined);
    }

    private function renderTemplate(string $appRoot): string
    {
        $template = file_get_contents(base_path('deploy/cpanel/index.php.template'));

        // Mirrors the deploy recipe's global sed substitution.
        return str_replace('__OBI_APP_ROOT__', $appRoot, $template);
    }

    private function runFrontController(string $index, string $uri): Process
    {
        $runner = dirname($index).'/runner.php';

        if (! is_file($runner)) {
            file_put_contents($runner, <<<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = $argv[2];
register_shutdown_function(static function (): void {
    $status = http_response_code();
    fwrite(STDERR, '__STATUS__='.($status === false ? '' : (string) $status).PHP_EOL);
});
require $argv[1];
PHP);
        }

        $process = new Process([PHP_BINARY, $runner, $index, $uri], dirname($index));
        $process->run();

        return $process;
    }

    private function statusFrom(string $stderr): ?int
    {
        if (preg_match('/^__STATUS__=(\d+)$/m', $stderr, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    private function makeSyntheticApp(string $appRoot): void
    {
        mkdir($appRoot.'/bootstrap', 0700, true);
        mkdir($appRoot.'/vendor', 0700, true);

        file_put_contents($appRoot.'/vendor/autoload.php', <<<'PHP'
<?php

namespace Illuminate\Http {
    final class Request
    {
        public function __construct(private string $path)
        {
        }

        public static function capture(): self
        {
            $uri = $_SERVER['REQUEST_URI'] ?? '/';
            $path = parse_url($uri, PHP_URL_PATH) ?: '/';

            return new self($path);
        }

        public function path(): string
        {
            return trim($this->path, '/');
        }
    }
}

namespace Illuminate\Foundation {
    final class Application
    {
        private string $publicPath = '';

        public function usePublicPath(string $path): self
        {
            $this->publicPath = $path;

            return $this;
        }

        public function handleRequest(\Illuminate\Http\Request $request): void
        {
            if ($request->path() === 'health') {
                http_response_code(200);
                header('Content-Type: application/json');
                echo '{"status":"ok"}';

                return;
            }

            http_response_code(404);
            header('Content-Type: application/json');
            echo '{"error":"not_found"}';
        }
    }
}
PHP);

        file_put_contents($appRoot.'/bootstrap/app.php', <<<'PHP'
<?php

return new \Illuminate\Foundation\Application();
PHP);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir().'/obi-front-controller-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            $path = $file->getPathname();

            if ($file->isDir() && ! $file->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
