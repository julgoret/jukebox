<?php

namespace Jukebox\Tests\Integration;

use Jukebox\Tests\Support\Response;
use Jukebox\Tests\Support\Server;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Prototype Android')]
final class AndroidPrototypeTest extends TestCase
{
    private const TOKEN = 'jeton-de-test';

    protected function setUp(): void
    {
        Server::configure($this->config());
    }

    private function config(array $values = []): array
    {
        return $values + [
            'ANDROID_PROTO_ENABLED' => '1',
            'ANDROID_PROTO_TOKEN' => self::TOKEN,
            'ANDROID_PROTO_TITLE' => 'Flux autorisé',
            'ANDROID_PROTO_STREAM_URL' => 'https://media.example.com/audio.mp3',
            'ANDROID_PROTO_ARTWORK_URL' => 'https://media.example.com/cover.jpg',
        ];
    }

    private function request(?string $token, string $method = 'GET'): Response
    {
        $headers = ['Accept: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => $headers,
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $body = file_get_contents(Server::instance()->url . '/android_prototype.php', false, $context);
        $lines = http_get_last_response_headers();
        self::assertIsArray($lines);
        return new Response((int) explode(' ', $lines[0])[1], '', $body);
    }

    #[TestDox('Renvoie le flux autorisé uniquement avec le bon jeton')]
    public function testAuthorized(): void
    {
        $response = $this->request(self::TOKEN);
        self::assertSame(200, $response->status);
        self::assertSame([
            'title' => 'Flux autorisé',
            'streamUrl' => 'https://media.example.com/audio.mp3',
            'artworkUrl' => 'https://media.example.com/cover.jpg',
        ], $response->json());
    }

    #[TestDox('Refuse un jeton absent ou incorrect sans divulguer le flux')]
    public function testUnauthorized(): void
    {
        foreach ([null, 'incorrect'] as $token) {
            $response = $this->request($token);
            self::assertSame(403, $response->status);
            self::assertStringNotContainsString('media.example.com', $response->body);
            self::assertStringNotContainsString(self::TOKEN, $response->body);
        }
    }

    #[TestDox('Reste fermé lorsque le prototype est désactivé')]
    public function testDisabled(): void
    {
        Server::configure($this->config(['ANDROID_PROTO_ENABLED' => '0']));
        self::assertSame(403, $this->request(self::TOKEN)->status);
    }

    #[TestDox('Refuse un flux HTTP distant ou une URL invalide')]
    public function testInvalidStream(): void
    {
        foreach (['http://media.example.com/audio.mp3', 'javascript:alert(1)'] as $url) {
            Server::configure($this->config(['ANDROID_PROTO_STREAM_URL' => $url]));
            $response = $this->request(self::TOKEN);
            self::assertSame(503, $response->status);
            self::assertStringNotContainsString($url, $response->body);
        }
    }

    #[TestDox('Accepte HTTP uniquement en loopback et limite la méthode à GET')]
    public function testLoopbackAndMethod(): void
    {
        Server::configure($this->config(['ANDROID_PROTO_STREAM_URL' => 'http://127.0.0.1:8000/audio.mp3']));
        self::assertSame(200, $this->request(self::TOKEN)->status);
        self::assertSame(405, $this->request(self::TOKEN, 'POST')->status);
    }
}
