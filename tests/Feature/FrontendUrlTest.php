<?php

namespace Tests\Feature;

use App\Support\FrontendUrl;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FrontendUrlTest extends TestCase
{
    #[DataProvider('frontendUrls')]
    public function test_links_resolve_to_the_frontend_origin_and_subdirectory(
        ?string $configured,
        string $application,
        string $request,
        ?string $origin,
        string $expected,
    ): void {
        config(['auth.frontend_url' => $configured, 'app.url' => $application]);
        Route::get('/testing/frontend-url', fn () => response()->json(['url' => FrontendUrl::base()]));

        $headers = $origin === null ? [] : ['Origin' => $origin];
        $this->getJson($request.'/testing/frontend-url', $headers)->assertOk()->assertJsonPath('url', $expected);
    }

    public static function frontendUrls(): array
    {
        return [
            'production default' => [null, 'https://rx931.com/_bocs', 'https://rx931.com', null, 'https://rx931.com/BOCS'],
            'relative production setting' => ['/BOCS/', 'http://rx931.com/_bocs', 'https://rx931.com', 'https://rx931.com', 'https://rx931.com/BOCS'],
            'empty setting' => ['', 'https://rx931.com/_bocs', 'https://rx931.com', null, 'https://rx931.com/BOCS'],
            'combined local container' => [null, 'http://localhost:9003', 'http://localhost:9003', null, 'http://localhost:9003/BOCS'],
            'local Vue server' => ['/BOCS', 'http://localhost:9003', 'http://localhost:9003', 'http://localhost:8080', 'http://localhost:8080/BOCS'],
            'local Vue with legacy app URL' => [null, 'http://rx931.com/_bocs', 'http://localhost:9003', 'http://localhost:8080', 'http://localhost:8080/BOCS'],
            'explicit frontend' => ['https://accounts.example.test/BOCS/', 'http://localhost:9003', 'http://localhost:9003', 'http://localhost:8080', 'https://accounts.example.test/BOCS'],
            'foreign origin' => ['/BOCS', 'https://rx931.com/_bocs', 'https://rx931.com', 'https://untrusted.example', 'https://rx931.com/BOCS'],
            'foreign host' => [null, 'https://rx931.com/_bocs', 'https://untrusted.example', 'https://untrusted.example', 'https://rx931.com/BOCS'],
        ];
    }

    public function test_console_links_use_the_configured_application_origin(): void
    {
        config(['auth.frontend_url' => '/BOCS', 'app.url' => 'https://rx931.com/_bocs']);

        $this->assertSame('https://rx931.com/BOCS', FrontendUrl::base());
    }
}
