<?php

namespace Tests\Feature;

use App\Http\Middleware\ForceHttps;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

/**
 * Uji hardening deployment (S15/S16/R3/R7): redirect HTTPS production,
 * default production-safe di .env.example, dan guard root .htaccess/web.config.
 * Tidak membutuhkan DB maupun jaringan.
 */
class DeploymentSecurityTest extends TestCase
{
    private function withEnvironment(string $env, Closure $callback): mixed
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = $env;

        try {
            return $callback();
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    private function handleForceHttps(string $url): SymfonyResponse
    {
        $middleware = new ForceHttps();
        $request = Request::create($url, 'GET');

        return $middleware->handle($request, function () {
            return new Response('ok', 200);
        });
    }

    public function test_force_https_redirects_http_in_production(): void
    {
        $originalForceHttps = config('app.force_https');
        config(['app.force_https' => true]);

        try {
            $response = $this->withEnvironment('production', function () {
                return $this->handleForceHttps('http://example.com/orders?page=2');
            });
        } finally {
            config(['app.force_https' => $originalForceHttps]);
        }

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('https://example.com/orders?page=2', $response->headers->get('Location'));
    }

    public function test_force_https_does_not_redirect_secure_request_in_production(): void
    {
        $originalForceHttps = config('app.force_https');
        config(['app.force_https' => true]);

        try {
            $response = $this->withEnvironment('production', function () {
                return $this->handleForceHttps('https://example.com/orders');
            });
        } finally {
            config(['app.force_https' => $originalForceHttps]);
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    public function test_force_https_can_be_disabled_in_production(): void
    {
        $originalForceHttps = config('app.force_https');
        config(['app.force_https' => false]);

        try {
            $response = $this->withEnvironment('production', function () {
                return $this->handleForceHttps('http://example.com/orders');
            });
        } finally {
            config(['app.force_https' => $originalForceHttps]);
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    public static function nonProductionEnvironments(): array
    {
        return [
            'testing' => ['testing'],
            'local' => ['local'],
        ];
    }

    #[DataProvider('nonProductionEnvironments')]
    public function test_force_https_does_not_redirect_outside_production(string $environment): void
    {
        $originalForceHttps = config('app.force_https');
        config(['app.force_https' => true]);

        try {
            $response = $this->withEnvironment($environment, function () {
                return $this->handleForceHttps('http://localhost:8000/orders');
            });
        } finally {
            config(['app.force_https' => $originalForceHttps]);
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', $response->getContent());
    }

    private function envExampleValue(string $key): ?string
    {
        $lines = preg_split('/\R/', (string) file_get_contents(base_path('.env.example')));

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, $key.'=')) {
                return trim(substr($line, strlen($key) + 1), " \t\n\r\0\x0B\"'");
            }
        }

        return null;
    }

    public function test_env_example_is_production_safe(): void
    {
        $this->assertSame('production', $this->envExampleValue('APP_ENV'));
        $this->assertSame('false', $this->envExampleValue('APP_DEBUG'));

        $appUrl = (string) $this->envExampleValue('APP_URL');
        $this->assertStringStartsWith('https://', $appUrl);

        $this->assertSame('warning', $this->envExampleValue('LOG_LEVEL'));
        $this->assertSame('true', $this->envExampleValue('SESSION_ENCRYPT'));
        $this->assertSame('true', $this->envExampleValue('SESSION_SECURE_COOKIE'));
        $this->assertSame('smtp', $this->envExampleValue('MAIL_MAILER'));
        $this->assertSame('smtp.example.com', $this->envExampleValue('MAIL_HOST'));
        $this->assertSame('587', $this->envExampleValue('MAIL_PORT'));
        $this->assertSame('tls', $this->envExampleValue('MAIL_SCHEME'));
    }

    public function test_root_htaccess_blocks_dotfiles_before_rewriting_to_public(): void
    {
        $path = base_path('.htaccess');
        $this->assertFileExists($path);

        $content = (string) file_get_contents($path);

        $this->assertStringContainsString('<FilesMatch', $content);
        $this->assertStringContainsString('Require all denied', $content);
        $this->assertStringContainsString('.env', $content);
        $this->assertStringContainsString('(^|/)\.(?!well-known', $content);
        $this->assertStringContainsString('public/$1', $content);
        $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/public/', $content);

        $denyPosition = strpos($content, '(^|/)\.(?!well-known');
        $rewritePosition = strpos($content, 'public/$1');

        $this->assertNotFalse($denyPosition);
        $this->assertNotFalse($rewritePosition);
        $this->assertLessThan($rewritePosition, $denyPosition, 'Aturan blokir dotfile harus dieksekusi sebelum rewrite ke public/.');
    }

    public function test_root_web_config_blocks_dotfiles_and_rewrites_to_public(): void
    {
        $path = base_path('web.config');
        $this->assertFileExists($path);

        $content = (string) file_get_contents($path);

        $previousUseErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $xml = simplexml_load_string($content);
        $xmlErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        $this->assertNotFalse($xml, 'web.config harus XML yang valid: '.implode('; ', array_map(
            static fn ($error) => trim($error->message),
            $xmlErrors
        )));

        $this->assertStringContainsString('name="Block dotfiles"', $content);
        $this->assertStringContainsString('statusCode="403"', $content);
        $this->assertStringContainsString('url="public/{R:1}"', $content);
        $this->assertStringContainsString('url="public/index.php"', $content);
        $this->assertStringContainsString('pattern="^/public/"', $content);
        $this->assertStringContainsString('negate="true"', $content);
        $this->assertStringContainsString('<add segment=".env" />', $content);
        $this->assertStringContainsString('<add segment=".git" />', $content);

        $denyPosition = strpos($content, 'Block dotfiles');
        $rewritePosition = strpos($content, 'Rewrite public assets');

        $this->assertNotFalse($denyPosition);
        $this->assertNotFalse($rewritePosition);
        $this->assertLessThan($rewritePosition, $denyPosition, 'Aturan blokir dotfile harus dieksekusi sebelum rewrite ke public/.');
    }
}
