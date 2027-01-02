<?php

namespace Jukebox\Tests\Integration;

use Jukebox\Tests\Support\Response;
use Jukebox\Tests\Support\Server;
use PHPUnit\Framework\Attributes\TestDox;

/** api.php seul, puis le vrai bin/jb. */
#[TestDox('Fichiers audio de l’utilisateur')]
final class AudioTest extends IntegrationTestCase
{
    private const CODE = 'kDF_OSyIFTU';
    private const CONFIG = ['OFFLINE_AUDIO' => '1'];

    private string $keyId;
    private string $directory;
    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        Server::configure(self::CONFIG);
        $this->keyId = str_repeat('a', 64);
        $this->directory = sys_get_temp_dir() . '/jukebox-cli-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/jukebox', 0700, true);
        array_map('unlink', self::storedFiles());
    }

    protected function tearDown(): void
    {
        array_map('unlink', self::storedFiles());
        array_map('unlink', [...glob($this->directory . '/jukebox/*'), ...glob($this->directory . '/*.*')]);
        rmdir($this->directory . '/jukebox');
        rmdir($this->directory);
    }

    /** @return list<string> */
    private static function storedFiles(): array
    {
        return glob(Server::environment()['AUDIO_PATH'] . '/*') ?: [];
    }

    private function createAllowedUser(string $name): int
    {
        $id = $this->createUser($name);
        self::execute('UPDATE users SET offline_audio = 1 WHERE id = ?', [$id]);
        return $id;
    }

    private function call(array $parameters, string $body = '', array $headers = []): Response
    {
        return $this->visitor()->request('POST', 'api.php?' . http_build_query($parameters), $body, [
            ...($headers ?: ['Content-Type: application/octet-stream']),
            'X-Jukebox-Token: ' . $this->token,
            'X-Jukebox-Key-Id: ' . $this->keyId,
        ]);
    }

    private function form(array $parameters, array $fields): Response
    {
        return $this->call($parameters, http_build_query($fields), ['Content-Type: application/x-www-form-urlencoded']);
    }

    private function connect(string $name): void
    {
        $response = $this->form(['action' => 'login'], ['email' => $name . '@example.com', 'password' => self::PASSWORD]);
        self::assertSame(200, $response->status, $response->body);
        $this->token = $response->json()['token'];
    }

    /** Piste d’une nouvelle playlist, dont la vidéo est $code. */
    private function track(int $user, string $code = self::CODE): int
    {
        $playlist = $this->createPlaylist($user, false, ['Titre ' . $code]);
        self::execute('UPDATE playlist SET yt_code = ? WHERE fk_session = ?', [$code, $playlist['id']]);
        return $playlist['tracks'][0];
    }

    private static function encrypted(int $audioSize = 100): string
    {
        return 'JBX1' . random_bytes(12 + $audioSize + 16);
    }

    private function upload(int $track, string $body, array $parameters = []): Response
    {
        return $this->call($parameters + ['action' => 'upload', 'id' => uuid7(), 'track' => $track, 'code' => self::CODE], $body);
    }

    #[TestDox('Login donne un jeton, logout le retire ; la base n’en garde que l’empreinte')]
    public function testLogin(): void
    {
        $this->createAllowedUser('alice');
        self::assertSame(401, $this->form(['action' => 'login'], ['email' => 'alice@example.com', 'password' => 'faux'])->status);
        self::assertSame(401, $this->call(['action' => 'account'])->status);

        $this->connect('alice');
        self::assertSame(hash('sha256', $this->token), self::rows('SELECT token_hash FROM api_tokens')[0]['token_hash']);
        self::assertSame(['email' => 'alice@example.com', 'key_id' => null, 'used' => 0, 'quota' => 1000 * 1024 * 1024], $this->call(['action' => 'account'])->json());

        self::assertSame(204, $this->call(['action' => 'logout'])->status);
        self::assertSame(401, $this->call(['action' => 'account'])->status);
    }

    #[TestDox('Deviner un mot de passe est limité, avec le même compteur que le site')]
    public function testLoginLimit(): void
    {
        $this->createAllowedUser('alice');
        $this->visitor()->post('login.php', ['email' => 'alice@example.com', 'password' => 'faux']);
        for ($i = 0; $i < 4; $i++) {
            $this->form(['action' => 'login'], ['email' => 'alice@example.com', 'password' => 'faux']);
        }
        self::assertSame(429, $this->form(['action' => 'login'], ['email' => 'alice@example.com', 'password' => self::PASSWORD])->status);
    }

    #[TestDox('Jeton refusé : expiré, compte désactivé, mot de passe changé')]
    public function testTokenEnds(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->connect('alice');
        self::execute('UPDATE api_tokens SET expires_at = ?', [time() - 1]);
        self::assertSame(401, $this->call(['action' => 'account'])->status);

        $this->connect('alice');
        $this->login('alice')->post('tr_settings.php', ['action' => 'password', 'current_password' => self::PASSWORD, 'password' => 'un-autre-mot-de-passe', 'password_confirmation' => 'un-autre-mot-de-passe']);
        self::assertSame(401, $this->call(['action' => 'account'])->status);

        $this->createAllowedUser('bob');
        $this->connect('bob');
        self::execute('INSERT INTO disabled_users (fk_user) SELECT id FROM users WHERE id <> ?', [$alice]);
        self::assertSame(401, $this->call(['action' => 'account'])->status);
    }

    #[TestDox('Fermé par défaut : sur le site, puis pour chaque compte')]
    public function testClosedByDefault(): void
    {
        $alice = $this->createUser('alice');
        $this->connect('alice');
        self::assertSame(403, $this->call(['action' => 'account'])->status);
        self::assertSame(403, $this->upload($this->track($alice), self::encrypted())->status);

        $admin = $this->runProgram([PHP_BINARY, dirname(__DIR__, 2) . '/bin/admin.php', 'audio:allow', 'alice@example.com']);
        self::assertSame(0, $admin['code'], $admin['out']);
        self::assertSame(200, $this->call(['action' => 'account'])->status);
        $this->runProgram([PHP_BINARY, dirname(__DIR__, 2) . '/bin/admin.php', 'audio:deny', 'alice@example.com']);
        self::assertSame(403, $this->call(['action' => 'account'])->status);

        Server::configure([]);
        self::assertSame(404, $this->call(['action' => 'account'])->status);
        self::assertSame(404, $this->visitor()->get('cli/jb.mjs')->status);
    }

    #[TestDox('N’ouvre pas de session et n’accepte que POST')]
    public function testNoSession(): void
    {
        $browser = $this->visitor();
        self::assertSame(401, $browser->request('POST', 'api.php?action=account')->status);
        self::assertSame([], $browser->cookies);
        self::assertSame(405, $browser->get('api.php?action=account')->status);
        // Être connecté au site ne suffit pas : aucun formulaire externe ne peut s’en servir.
        $this->createAllowedUser('alice');
        self::assertSame(401, $this->login('alice')->request('POST', 'api.php?action=reset')->status);
    }

    #[TestDox('Liste les titres demandés, ou tous, du compte seulement')]
    public function testTracks(): void
    {
        $alice = $this->createAllowedUser('alice');
        $wanted = $this->track($alice);
        $other = $this->track($alice, 'crblDrrcunQ');
        $this->track($this->createUser('bob'));
        self::execute('INSERT INTO audio_files (id, fk_user, yt_code, updated_at) VALUES (?, ?, ?, ?)', [uuid7(), $alice, self::CODE, time()]);

        $this->connect('alice');
        $playlist = (int) self::rows('SELECT fk_session FROM playlist WHERE id = ?', [$wanted])[0]['fk_session'];
        $expected = ['id' => $wanted, 'playlist_id' => $playlist, 'playlist' => 'Ma playlist', 'title' => 'Titre ' . self::CODE, 'yt_code' => self::CODE, 'status' => 'pending', 'size' => 0];
        self::assertSame([$expected], $this->call(['action' => 'tracks'])->json());
        $all = $this->call(['action' => 'tracks', 'all' => '1'])->json();
        self::assertSame([$wanted => 'pending', $other => null], array_column($all, 'status', 'id'));
    }

    #[TestDox('Associe un fichier, et ne le remplace que sur demande')]
    public function testUpload(): void
    {
        $alice = $this->createAllowedUser('alice');
        $track = $this->track($alice);
        $this->connect('alice');
        $file = self::encrypted();
        self::assertSame(204, $this->upload($track, $file)->status);
        self::assertSame(409, $this->upload($track, self::encrypted())->status);
        self::assertSame([$file], array_map('file_get_contents', self::storedFiles()));

        $new = self::encrypted(50);
        self::assertSame(204, $this->upload($track, $new, ['replace' => '1'])->status);
        self::assertSame([$new], array_map('file_get_contents', self::storedFiles()));
        self::assertSame(strlen($new), $this->call(['action' => 'account'])->json()['used']);
        self::assertSame('ready', $this->call(['action' => 'tracks'])->json()[0]['status']);
    }

    #[TestDox('La page marque les titres qui ont un fichier, pour leur propriétaire seulement')]
    public function testMarker(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->createAllowedUser('bob');
        $playlist = $this->createPlaylist($alice, true, ['Avec', 'Sans']);
        self::execute('UPDATE playlist SET yt_code = ? WHERE id = ?', ['crblDrrcunQ', $playlist['tracks'][1]]);
        $page = 'index.php?session=' . $playlist['hash'];
        $marks = static fn (Response $response): int => substr_count($response->body, 'aria-label="Fichier audio présent"');
        $browser = $this->login('alice');
        self::assertSame(0, $marks($browser->get($page)));

        $this->connect('alice');
        self::assertSame(204, $this->upload($playlist['tracks'][0], self::encrypted())->status);
        $body = $browser->get($page);
        self::assertSame(1, $marks($body));
        self::assertLessThan(strpos($body->body, 'data-id="' . $playlist['tracks'][1] . '"'), strpos($body->body, 'Fichier audio présent'));
        self::assertSame(0, $marks($this->login('bob')->get($page)));
        self::assertSame(0, $marks($this->visitor()->get($page)));

        Server::configure([]);
        self::assertStringNotContainsString('track-audio', $browser->get($page)->body);
    }

    #[TestDox('Marque à télécharger un titre ou toute la playlist, pour son propriétaire seulement')]
    public function testQueue(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->createAllowedUser('bob');
        $playlist = $this->createPlaylist($alice, true, ['Un', 'Deux', 'Trois', 'Sans vidéo']);
        foreach ([self::CODE, 'crblDrrcunQ', 'aaaaaaaaaaa', null] as $i => $code) {
            self::execute('UPDATE playlist SET yt_code = ? WHERE id = ?', [$code, $playlist['tracks'][$i]]);
        }
        [$one, $two, $three, $empty] = $playlist['tracks'];
        $foreign = $this->track($alice, 'bbbbbbbbbbb');
        $page = 'index.php?session=' . $playlist['hash'];
        $browser = $this->login('alice');
        $queue = ['action' => 'queue', 'session' => $playlist['hash'], 'wanted' => true];
        $send = static fn (array $fields): Response => $browser->postJson('tr_offline.php', $fields + $queue);

        foreach ([$this->visitor(), $this->login('bob')] as $other) {
            self::assertSame(404, $other->postJson('tr_offline.php', $queue)->status);
            self::assertStringNotContainsString('data-download', $other->get($page)->body);
            self::assertStringNotContainsString('data-download', $other->get('index.php')->body);
        }
        self::assertSame(404, $send(['track' => $foreign])->status);
        self::assertSame(400, $send(['track' => 'x'])->status);
        self::assertSame(400, $send(['wanted' => '1'])->status);
        self::assertSame(419, $browser->request('POST', 'tr_offline.php', json_encode($queue), ['Content-Type: application/json'])->status);
        self::assertSame([], self::rows('SELECT id FROM audio_files'));

        self::assertSame(['wanted' => [$two], 'missing' => 3], $send(['track' => $two])->json());
        self::assertSame(['wanted' => [$two], 'missing' => 3], $send(['track' => $two])->json());
        $body = $browser->get($page)->body;
        self::assertSame(3, substr_count($body, 'data-download-track='));
        self::assertMatchesRegularExpression('/data-download-track="' . $two . '"[^>]* checked>/', $body);
        self::assertDoesNotMatchRegularExpression('/data-download-track="' . $one . '"[^>]* checked>/', $body);
        self::assertStringNotContainsString('data-download-track="' . $empty . '"', $body);
        self::assertStringContainsString('data-wanted="1" data-missing="3"', $browser->get('index.php')->body);

        $this->connect('alice');
        self::assertSame([$two], array_column($this->call(['action' => 'tracks'])->json(), 'id'));
        self::assertSame(204, $this->upload($one, self::encrypted())->status);
        self::assertSame(['wanted' => [$two, $three], 'missing' => 2], $send([])->json());
        self::assertSame(['wanted' => [$two], 'missing' => 2], $send(['track' => $three, 'wanted' => false])->json());

        self::assertSame(['wanted' => [], 'missing' => 2], $send(['wanted' => false])->json());
        self::assertSame([['yt_code' => self::CODE, 'status' => 'ready']], self::rows('SELECT yt_code, status FROM audio_files'), 'Décocher ne supprime aucun fichier.');
        self::assertCount(1, self::storedFiles());
    }

    /** Clé publique de la bonne taille : le site ne regarde que sa forme. */
    private static function publicKey(): string
    {
        return base64_encode(random_bytes(422));
    }

    #[TestDox('Le fichier n’est lu que par son propriétaire ; pour les autres, comme s’il n’existait pas')]
    public function testPlayback(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->createAllowedUser('bob');
        $playlist = $this->createPlaylist($alice, true, ['Avec', 'Sans']);
        self::execute('UPDATE playlist SET yt_code = ? WHERE id = ?', ['crblDrrcunQ', $playlist['tracks'][1]]);
        $page = 'index.php?session=' . $playlist['hash'];
        $before = $this->visitor()->get($page)->body;
        $this->connect('alice');
        $file = self::encrypted();
        $id = uuid7();
        self::assertSame(204, $this->upload($playlist['tracks'][0], $file, ['id' => $id])->status);

        $owner = $this->login('alice');
        $response = $owner->get('audio.php?id=' . $id);
        self::assertSame([200, $file], [$response->status, $response->body]);
        $body = $owner->get($page)->body;
        self::assertSame(1, substr_count($body, '"audio":"' . $id . '"'));
        self::assertStringContainsString('"storage":{', $body);

        $others = ['visiteur' => $this->visitor(), 'autre compte autorisé' => $this->login('bob')];
        foreach ($others as $name => $browser) {
            $body = $browser->get($page)->body;
            foreach ([$id, '"audio"', 'storage', 'track-audio', 'Fichier audio'] as $hint) {
                self::assertStringNotContainsString($hint, $body, $name);
            }
            self::assertEquals($browser->get('audio.php?id=' . uuid7()), $browser->get('audio.php?id=' . $id), $name);
            self::assertSame(404, $browser->get('audio.php?id=' . $id)->status, $name);
            self::assertSame(404, $browser->postJson('tr_offline.php', ['action' => 'device', 'session' => $playlist['hash'], 'public_key' => self::publicKey()])->status, $name);
        }
        self::assertSame($before, $this->visitor()->get($page)->body, 'La page publique ne change pas avec l’envoi.');
        self::assertSame([], self::rows('SELECT id FROM audio_devices'));

        $missing = $owner->get('audio.php?id=' . uuid7());
        self::assertEquals($missing, $others['visiteur']->get('audio.php?id=' . $id));
        foreach (['audio.php', 'audio.php?id[]=' . $id, 'audio.php?id=../../config'] as $path) {
            self::assertEquals($missing, $owner->get($path), $path);
        }
        self::execute('UPDATE users SET offline_audio = 0 WHERE id = ?', [$alice]);
        self::assertEquals($missing, $owner->get('audio.php?id=' . $id));
        self::assertStringNotContainsString($id, $owner->get($page)->body);
        self::execute('UPDATE users SET offline_audio = 1 WHERE id = ?', [$alice]);
        Server::configure([]);
        self::assertEquals($missing, $owner->get('audio.php?id=' . $id));
        self::assertStringNotContainsString($id, $owner->get($page)->body);
    }

    #[TestDox('Un navigateur s’enregistre s’il a un fichier à lire, puis reçoit sa clé une fois autorisé')]
    public function testBrowserDevice(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->createAllowedUser('bob');
        $track = $this->track($alice);
        $empty = $this->createPlaylist($alice, false, ['Sans fichier']);
        self::execute('UPDATE playlist SET yt_code = ? WHERE id = ?', ['crblDrrcunQ', $empty['tracks'][0]]);
        $hash = self::rows('SELECT s.hash FROM sessions s JOIN playlist p ON p.fk_session = s.id WHERE p.id = ?', [$track])[0]['hash'];
        $register = ['action' => 'device', 'session' => $hash, 'public_key' => self::publicKey()];
        $browser = $this->login('alice');
        self::assertSame(404, $browser->postJson('tr_offline.php', $register)->status, 'Aucun fichier envoyé.');
        $this->connect('alice');
        self::assertSame(204, $this->upload($track, self::encrypted())->status);

        self::assertSame(404, $browser->postJson('tr_offline.php', ['session' => $empty['hash']] + $register)->status);
        self::assertSame(400, $browser->postJson('tr_offline.php', ['public_key' => 'courte'] + $register)->status);
        self::assertSame(400, $browser->postJson('tr_offline.php', ['action' => 'autre'])->status);
        self::assertSame(405, $browser->get('tr_offline.php')->status);
        self::assertSame(419, $browser->request('POST', 'tr_offline.php', json_encode($register), ['Content-Type: application/json'])->status);
        self::execute('INSERT INTO audio_devices (id, fk_user, public_key, created_at) VALUES (?, ?, ?, ?)', [uuid7(), $alice, 'oubliée', time() - AUDIO_DEVICE_WAIT - 1]);

        $device = $browser->postJson('tr_offline.php', $register)->json();
        self::assertNull($device['wrapped_key']);
        $waiting = $this->call(['action' => 'devices'])->json();
        self::assertSame([[$device['id'], $register['public_key']]], array_map(static fn (array $row): array => [$row['id'], $row['public_key']], $waiting));

        $wrapped = str_repeat('A', 512);
        self::assertSame(204, $this->form(['action' => 'device', 'id' => $device['id']], ['wrapped_key' => $wrapped])->status);
        self::assertSame(['files' => array_column(self::rows('SELECT id FROM audio_files'), 'id')], $browser->postJson('tr_offline.php', ['action' => 'files'])->json());
        self::assertSame(['files' => []], $this->login('bob')->postJson('tr_offline.php', ['action' => 'files'])->json());
        self::assertSame(404, $this->visitor()->postJson('tr_offline.php', ['action' => 'files'])->status);

        $ask = ['action' => 'device', 'id' => $device['id']];
        self::assertSame(['id' => $device['id'], 'wrapped_key' => $wrapped], $browser->postJson('tr_offline.php', $ask)->json());
        self::assertSame(404, $this->login('bob')->postJson('tr_offline.php', $ask)->status);

        self::assertSame(204, $this->call(['action' => 'reset'])->status);
        self::assertNull($browser->postJson('tr_offline.php', $ask)->json()['wrapped_key']);
    }

    #[TestDox('jb pair : lien avec la clé du compte, et navigateur qui dépose sa propre clé')]
    public function testPair(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->createAllowedUser('bob');
        $track = (string) $this->track($alice);
        $song = $this->directory . '/a.mp3';
        file_put_contents($song, 'ID3 audio');
        $this->succeed(['login', Server::instance()->url, 'alice@example.com', '--stdin'], self::PASSWORD);
        $this->refuse(['pair'], 'envoie d’abord un fichier');
        $browser = $this->login('alice');
        $register = ['action' => 'device', 'public_key' => self::publicKey()];
        self::assertSame(404, $browser->postJson('tr_offline.php', $register)->status, 'Aucun fichier envoyé.');
        $this->succeed(['upload', $track, $song]);

        $pair = $this->json(['pair']);
        self::assertSame(Server::instance()->url . '/pair.php#' . $pair['code'], $pair['url']);
        $secret = hex2bin(trim(file_get_contents(glob($this->directory . '/jukebox/secret-*')[0])));
        $key = hash_hkdf('sha256', $secret, 32, 'jukebox-account|' . $alice);
        $bytes = base64_decode(strtr($pair['code'], '-_', '+/'), true);
        self::assertSame($key . substr(hash('sha256', 'jukebox-pair|' . $alice . '|' . $key, true), 0, 4), $bytes);
        self::assertStringContainsString($pair['url'], $this->succeed(['pair']));

        $device = $browser->postJson('tr_offline.php', $register)->json()['id'];
        $authorize = ['action' => 'authorize', 'id' => $device, 'wrapped_key' => str_repeat('A', 512)];
        self::assertSame(404, $this->login('bob')->postJson('tr_offline.php', $authorize)->status);
        self::assertSame(404, $this->visitor()->postJson('tr_offline.php', $authorize)->status);
        self::assertSame(400, $browser->postJson('tr_offline.php', ['wrapped_key' => 'courte'] + $authorize)->status);
        self::assertSame(404, $browser->postJson('tr_offline.php', ['id' => uuid7()] + $authorize)->status);
        self::assertNull(self::rows('SELECT wrapped_key FROM audio_devices')[0]['wrapped_key']);
        foreach (['A', 'B'] as $letter) {
            self::assertSame(200, $browser->postJson('tr_offline.php', ['wrapped_key' => str_repeat($letter, 512)] + $authorize)->status);
            self::assertSame(str_repeat($letter, 512), self::rows('SELECT wrapped_key FROM audio_devices')[0]['wrapped_key']);
        }
    }

    #[TestDox('Clé ouverte par le mot de passe : sur demande, rechiffrée par l’utilisateur, oubliée si l’administration le remplace')]
    public function testPasswordKey(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->connect('alice');
        self::assertSame(204, $this->upload($this->track($alice), self::encrypted())->status);
        $browser = $this->login('alice');
        $register = ['action' => 'device', 'public_key' => self::publicKey()];
        $device = $browser->postJson('tr_offline.php', $register)->json();
        self::assertNull($device['password_key']);
        self::assertStringContainsString('pair-keep', $browser->get('pair.php')->body);
        self::assertStringNotContainsString('data-audio-password', $browser->get('settings.php')->body);

        $stored = static fn (): ?string => self::rows('SELECT audio_password_key FROM users WHERE id = ?', [$alice])[0]['audio_password_key'];
        $save = ['action' => 'password', 'password' => self::PASSWORD, 'password_key' => str_repeat('A', 80)];
        self::assertSame(422, $browser->postJson('tr_offline.php', ['password' => 'faux'] + $save)->status);
        self::assertSame(400, $browser->postJson('tr_offline.php', ['password_key' => 'courte'] + $save)->status);
        self::assertSame(404, $this->visitor()->postJson('tr_offline.php', $save)->status);
        self::assertNull($stored());
        self::assertSame(200, $browser->postJson('tr_offline.php', $save)->status);
        self::assertSame($save['password_key'], $stored());

        $ask = ['action' => 'device', 'id' => $device['id']];
        self::assertSame($save['password_key'], $browser->postJson('tr_offline.php', $ask)->json()['password_key']);
        $browser->postJson('tr_offline.php', ['action' => 'authorize', 'id' => $device['id'], 'wrapped_key' => str_repeat('B', 512)]);
        self::assertArrayNotHasKey('password_key', $browser->postJson('tr_offline.php', $ask)->json());
        self::assertStringNotContainsString('pair-keep', $browser->get('pair.php')->body);

        $change = static fn (string $old, string $new, string $key): array => ['action' => 'password', 'current_password' => $old, 'password' => $new, 'password_confirmation' => $new, 'audio_key' => $key];
        $browser->post('tr_settings.php', $change('faux', 'un-autre-mot-de-passe', str_repeat('C', 80)));
        self::assertSame($save['password_key'], $stored(), 'Mot de passe refusé : rien ne change.');
        $browser->post('tr_settings.php', $change(self::PASSWORD, 'un-autre-mot-de-passe', str_repeat('C', 80)));
        self::assertSame(str_repeat('C', 80), $stored());
        $browser->post('tr_settings.php', $change('un-autre-mot-de-passe', self::PASSWORD, ''));
        self::assertNull($stored(), 'Sans JavaScript, la clé ne s’ouvrirait plus.');
        self::assertStringContainsString('jb pair', $browser->get('settings.php')->body);
        $browser->post('tr_settings.php', $change(self::PASSWORD, 'un-autre-mot-de-passe', str_repeat('C', 80)));
        self::assertNull($stored(), 'Changer de mot de passe n’active pas l’option.');

        $save['password'] = 'un-autre-mot-de-passe';
        $browser->postJson('tr_offline.php', $save);
        $browser->post('tr_settings.php', ['action' => 'forget_audio_key']);
        self::assertNull($stored());
        $browser->postJson('tr_offline.php', $save);
        $this->runProgram([PHP_BINARY, dirname(__DIR__, 2) . '/bin/admin.php', 'user:password', 'alice@example.com', '--yes']);
        self::assertNull($stored());
    }

    #[TestDox('pair.php : formulaire si la fonction est ouverte, et retour après la connexion')]
    public function testPairPage(): void
    {
        $alice = $this->createUser('alice');
        $visitor = $this->visitor();
        self::assertStringContainsString('login.php?next=pair', $visitor->get('pair.php')->body);
        self::assertStringContainsString('name="next" value="pair"', $visitor->get('login.php?next=pair')->body);
        $form = ['email' => 'alice@example.com', 'password' => self::PASSWORD];
        self::assertSame('index.php', $this->visitor()->post('login.php', $form + ['next' => 'https://example.com'])->location);
        self::assertSame('pair.php', $visitor->post('login.php', $form + ['next' => 'pair'])->location);
        self::assertStringNotContainsString('pair-form', $visitor->get('pair.php')->body);
        self::execute('UPDATE users SET offline_audio = 1 WHERE id = ?', [$alice]);
        self::assertStringContainsString('pair-form', $visitor->get('pair.php')->body);
    }

    #[TestDox('Réglage : fichiers d’abord par défaut, YouTube seul si la case est décochée')]
    public function testSource(): void
    {
        $alice = $this->createUser('alice');
        $browser = $this->login('alice');
        self::assertStringNotContainsString('audio_source', $browser->get('settings.php')->body);
        self::assertStringNotContainsString('device-audio', $browser->get('settings.php')->body);

        self::execute('UPDATE users SET offline_audio = 1 WHERE id = ?', [$alice]);
        $playlist = $this->createPlaylist($alice, false, ['Un']);
        $this->connect('alice');
        self::assertSame(204, $this->upload($playlist['tracks'][0], self::encrypted())->status);
        $page = 'index.php?session=' . $playlist['hash'];
        $box = 'type="checkbox" name="audio_source" value="storage"';
        self::assertStringContainsString($box . ' checked', $browser->get('settings.php')->body);
        self::assertStringContainsString('"audio":', $browser->get($page)->body);

        $browser->post('tr_settings.php', ['action' => 'preferences', 'audio_source' => 'youtube']);
        self::assertStringContainsString($box . '>', $browser->get('settings.php')->body);
        self::assertStringContainsString('id="device-audio"', $browser->get('settings.php')->body, 'Le cache reste visible si la case est décochée.');
        $body = $browser->get($page)->body;
        self::assertStringNotContainsString('"audio":', $body);
        self::assertStringNotContainsString('"storage":', $body);
        self::assertStringContainsString('Fichier audio présent', $body);
        $browser->post('tr_settings.php', ['action' => 'preferences', 'audio_source' => 'storage']);
        self::assertStringContainsString('"audio":', $browser->get($page)->body);
    }

    #[TestDox('Supprime un fichier, et lui seul ; le titre peut en recevoir un autre')]
    public function testDelete(): void
    {
        $alice = $this->createAllowedUser('alice');
        $bob = $this->createAllowedUser('bob');
        $this->connect('bob');
        $bobTrack = $this->track($bob);
        $bobFile = self::encrypted();
        self::assertSame(204, $this->upload($bobTrack, $bobFile)->status);

        $this->connect('alice');
        $track = $this->track($alice);
        self::assertSame(404, $this->call(['action' => 'delete', 'track' => $track])->status);
        self::assertSame(204, $this->upload($track, self::encrypted())->status);
        self::assertSame(404, $this->call(['action' => 'delete', 'track' => $bobTrack])->status);
        self::assertSame(404, $this->call(['action' => 'delete'])->status);
        self::assertCount(2, self::storedFiles());

        self::assertSame(204, $this->call(['action' => 'delete', 'track' => $track])->status);
        self::assertSame([$bobFile], array_map('file_get_contents', self::storedFiles()));
        self::assertSame(0, $this->call(['action' => 'account'])->json()['used']);
        self::assertSame('pending', $this->call(['action' => 'tracks'])->json()[0]['status']);
        self::assertSame(204, $this->upload($track, self::encrypted())->status);
    }

    #[TestDox('Refuse la piste d’un autre compte, une autre vidéo et un identifiant déjà pris')]
    public function testForeignUpload(): void
    {
        $alice = $this->createAllowedUser('alice');
        $bob = $this->createAllowedUser('bob');
        $this->connect('bob');
        $id = uuid7();
        $file = self::encrypted();
        self::assertSame(204, $this->upload($this->track($bob), $file, ['id' => $id])->status);

        $this->connect('alice');
        $track = $this->track($alice);
        self::assertSame(404, $this->upload(self::rows('SELECT MIN(id) AS id FROM playlist')[0]['id'], self::encrypted())->status);
        self::assertSame(404, $this->upload($track, self::encrypted(), ['code' => 'crblDrrcunQ'])->status);
        self::assertSame(400, $this->upload($track, self::encrypted(), ['id' => '../../config'])->status);
        self::assertSame(409, $this->upload($track, self::encrypted(), ['id' => $id])->status);
        self::assertSame([$file], array_map('file_get_contents', self::storedFiles()));
        self::assertSame([], $this->call(['action' => 'tracks'])->json());
    }

    #[TestDox('Refuse un fichier en clair, incomplet ou trop lourd, sans rien garder')]
    public function testInvalidUpload(): void
    {
        $track = $this->track($this->createAllowedUser('alice'));
        $this->connect('alice');
        foreach ([[400, ''], [400, 'JBX1'], [400, 'ID3 ' . random_bytes(100)], [413, self::encrypted(AUDIO_MAX_SIZE)]] as [$status, $body]) {
            self::assertSame($status, $this->upload($track, $body)->status);
            self::assertSame([], self::storedFiles());
        }
        self::assertSame(204, $this->upload($track, self::encrypted(AUDIO_MAX_SIZE - 32))->status);
    }

    #[TestDox('Le quota compte la place libérée par un remplacement')]
    public function testQuota(): void
    {
        Server::configure(self::CONFIG + ['AUDIO_QUOTA_MB' => '1']);
        $alice = $this->createAllowedUser('alice');
        $first = $this->track($alice);
        $second = $this->track($alice, 'crblDrrcunQ');
        $this->connect('alice');
        $file = self::encrypted(700000);
        self::assertSame(204, $this->upload($first, $file)->status);
        self::assertSame(507, $this->upload($second, $file, ['code' => 'crblDrrcunQ'])->status);
        self::assertSame(204, $this->upload($first, $file, ['replace' => '1'])->status);
        self::assertCount(1, self::storedFiles());
    }

    #[TestDox('Oublie les titres retirés des playlists, puis leurs fichiers, et les envois abandonnés')]
    public function testCleaning(): void
    {
        $alice = $this->createAllowedUser('alice');
        $this->connect('alice');
        $kept = uuid7();
        self::assertSame(204, $this->upload($this->track($alice), self::encrypted(), ['id' => $kept])->status);
        $track = $this->track($alice, 'crblDrrcunQ');
        self::assertSame(204, $this->upload($track, self::encrypted(), ['code' => 'crblDrrcunQ'])->status);
        $folder = Server::environment()['AUDIO_PATH'] . '/';
        touch($folder . $kept . '.00000000.part');
        self::execute('DELETE FROM playlist WHERE id = ?', [$track]);

        // Fichiers récents : peut-être un envoi en cours.
        self::assertCount(1, $this->call(['action' => 'tracks'])->json());
        self::assertCount(3, self::storedFiles());
        foreach (self::storedFiles() as $path) {
            touch($path, time() - AUDIO_ABANDONED - 1);
        }
        $this->call(['action' => 'tracks']);
        self::assertSame([$folder . $kept . '.jbx'], self::storedFiles());
    }

    #[TestDox('Autorise seulement ses propres téléphones, une fois')]
    public function testDevices(): void
    {
        $ids = [];
        foreach (['alice', 'bob'] as $name) {
            $ids[$name] = uuid7();
            self::execute('INSERT INTO audio_devices (id, fk_user, public_key, created_at) VALUES (?, ?, ?, ?)', [$ids[$name], $this->createAllowedUser($name), 'cle', 1000]);
        }
        $this->connect('alice');
        self::assertSame([['id' => $ids['alice'], 'public_key' => 'cle', 'created_at' => 1000]], $this->call(['action' => 'devices'])->json());

        $fields = ['wrapped_key' => str_repeat('A', 512)];
        self::assertSame(400, $this->form(['action' => 'device', 'id' => $ids['alice']], ['wrapped_key' => 'courte'])->status);
        self::assertSame(404, $this->form(['action' => 'device', 'id' => $ids['bob']], $fields)->status);
        self::assertSame(204, $this->form(['action' => 'device', 'id' => $ids['alice']], $fields)->status);
        self::assertSame(404, $this->form(['action' => 'device', 'id' => $ids['alice']], $fields)->status);
        self::assertSame([], $this->call(['action' => 'devices'])->json());
    }

    /** @return array{code: int, out: string} */
    private function runProgram(array $command, array $env = [], string $input = ''): array
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, $env + Server::environment() + ['PATH' => getenv('PATH'), 'HOME' => getenv('HOME')]);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        return ['code' => proc_close($process), 'out' => $out];
    }

    private function jukebox(array $args, string $input = ''): array
    {
        return $this->runProgram(['node', dirname(__DIR__, 2) . '/bin/jb', ...$args], ['XDG_CONFIG_HOME' => $this->directory], $input);
    }

    /** Sortie standard seule : les avertissements n’ont pas à s’y trouver. */
    private function json(array $args, string $input = ''): array
    {
        $command = ['sh', '-c', 'exec node "$@" 2>/dev/null', 'sh', dirname(__DIR__, 2) . '/bin/jb', ...$args, '--json'];
        $result = $this->runProgram($command, ['XDG_CONFIG_HOME' => $this->directory], $input);
        self::assertSame(0, $result['code'], $result['out']);
        return json_decode($result['out'], true, 512, JSON_THROW_ON_ERROR);
    }

    private function succeed(array $args, string $input = ''): string
    {
        $result = $this->jukebox($args, $input);
        self::assertSame(0, $result['code'], $result['out']);
        return $result['out'];
    }

    private function refuse(array $args, string $message): void
    {
        $result = $this->jukebox($args);
        self::assertSame(1, $result['code'], $result['out']);
        self::assertStringContainsString($message, $result['out']);
    }

    #[TestDox('bin/jb : login, list, upload, remplacement, logout')]
    public function testTool(): void
    {
        $alice = $this->createAllowedUser('alice');
        $track = (string) $this->track($alice);
        self::execute('UPDATE playlist SET title = ? WHERE id = ?', ["Piège\e[2J", $track]);
        $song = $this->directory . '/Chut, mon fichier.mp3';
        file_put_contents($song, 'ID3 première version');

        $this->refuse(['list'], 'jb login');
        $this->succeed(['login', Server::instance()->url, 'alice@example.com', '--stdin'], self::PASSWORD . "\n");
        self::assertSame(0600, fileperms($this->directory . '/jukebox/login.json') & 0777);
        self::assertStringContainsString('Aucun titre demandé', $this->succeed(['list']));
        $list = $this->succeed(['list', '--all']);
        self::assertStringContainsString($track, $list);
        self::assertStringNotContainsString("\e", $list);

        self::assertStringContainsString('Sauvegarde ce fichier', $this->succeed(['upload', $track, $song]));
        self::assertStringContainsString('prêt', $this->succeed(['list']));
        self::assertSame('ID3 première version', $this->decrypt($alice));
        $this->refuse(['upload', $track, $song], '--replace');
        file_put_contents($song, 'ID3 seconde version');
        $this->succeed(['upload', $track, $song, '--replace']);
        self::assertSame('ID3 seconde version', $this->decrypt($alice));
        self::assertSame('ready', json_decode($this->succeed(['list', '--json']), true)[0]['status']);
        $this->refuse(['upload', '999999', $song], 'Aucun titre');

        // Le nom du fichier ne quitte pas l’ordinateur.
        self::assertStringNotContainsString('Chut', $this->serverLog());
        $this->succeed(['logout']);
        self::assertSame([], self::rows('SELECT token_hash FROM api_tokens'));
        self::assertCount(1, glob($this->directory . '/jukebox/*'), 'Il ne reste que le secret.');
    }

    /** Déchiffre avec OpenSSL le seul fichier présent : contrôle le format indépendamment de l’outil. */
    private function decrypt(int $user): string|false
    {
        $path = self::storedFiles()[0];
        $file = file_get_contents($path);
        $secret = hex2bin(trim(file_get_contents(glob($this->directory . '/jukebox/secret-*')[0])));
        $key = hash_hkdf('sha256', $secret, 32, 'jukebox-account|' . $user);
        return openssl_decrypt(substr($file, 16, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($file, 4, 12), substr($file, -16), 'JBX1|' . basename($path, '.jbx') . '|' . self::CODE);
    }

    #[TestDox('bin/jb : secret perdu, refusé jusqu’à reset')]
    public function testToolReset(): void
    {
        $alice = $this->createAllowedUser('alice');
        $track = (string) $this->track($alice);
        $song = $this->directory . '/a.mp3';
        file_put_contents($song, 'ID3 audio');
        $this->succeed(['login', Server::instance()->url, 'alice@example.com', '--stdin'], self::PASSWORD);
        $this->succeed(['upload', $track, $song]);
        array_map('unlink', glob($this->directory . '/jukebox/secret-*'));

        $this->refuse(['upload', $track, $song, '--replace'], 'jb reset');
        $this->refuse(['reset'], '--yes');
        $this->succeed(['reset', '--yes']);
        self::assertSame([], self::storedFiles());
        self::assertStringContainsString('demandé', $this->succeed(['list']));
        $this->succeed(['upload', $track, $song]);
        self::assertSame('ID3 audio', $this->decrypt($alice));
    }

    #[TestDox('bin/jb : ls, cd et rm, comme des dossiers')]
    public function testToolFolders(): void
    {
        $alice = $this->createAllowedUser('alice');
        $track = (string) $this->track($alice);
        $other = (string) $this->track($alice, 'crblDrrcunQ');
        $route = (string) self::rows('SELECT fk_session FROM playlist WHERE id = ?', [$track])[0]['fk_session'];
        $song = $this->directory . '/a.mp3';
        file_put_contents($song, 'ID3 audio');
        $this->succeed(['login', Server::instance()->url, 'alice@example.com', '--stdin'], self::PASSWORD);

        self::assertStringContainsString('0/1         -  Ma playlist/', $this->succeed(['ls']));
        $this->refuse(['cd', 'Ma playlist'], 'précise le numéro');
        $this->refuse(['cd', 'Absente'], 'Aucune playlist');
        $this->refuse(['rm', 'Titre ' . self::CODE], 'jb cd');
        self::execute('UPDATE sessions SET nom = ? WHERE id = ?', ['Été', $route]);
        self::assertSame("/Été\n", $this->succeed(['cd', 'été']));
        $list = $this->succeed(['ls']);
        self::assertStringContainsString('Titre ' . self::CODE, $list);
        self::assertStringNotContainsString('crblDrrcunQ', $list);
        self::assertStringContainsString('Ma playlist/', $this->succeed(['ls', '/']));
        self::assertStringContainsString('crblDrrcunQ', $this->succeed(['ls', 'Ma playlist']));

        $this->succeed(['upload', 'titre ' . self::CODE, $song]);
        $this->refuse(['rm', $track, $other], 'Rien n’a été supprimé');
        self::assertCount(1, self::storedFiles());
        self::assertStringContainsString('Fichier supprimé', $this->succeed(['rm', $track]));
        self::assertSame([], self::storedFiles());
        $this->refuse(['rm', $track], 'n’a pas de fichier');
        $this->succeed(['upload', $track, $song]);
        self::assertSame('ID3 audio', $this->decrypt($alice));

        self::execute('DELETE FROM playlist WHERE id = ?', [$track]);
        $this->refuse(['ls'], 'n’existe plus');
        self::assertSame("/\n", $this->succeed(['cd', '..']));
        self::assertStringContainsString('Ma playlist/', $this->succeed(['ls']));
    }

    #[TestDox('bin/jb : morceaux de noms, titres sans fichier et erreurs qui disent quoi corriger')]
    public function testToolErgonomics(): void
    {
        $alice = $this->createAllowedUser('alice');
        $tracks = array_map('strval', $this->createPlaylist($alice, false, ['Bénabar - Le dîner', 'Bénabar - L’effet papillon', 'Le sud'])['tracks']);
        foreach (['aaaaaaaaaaa', 'bbbbbbbbbbb', 'ccccccccccc'] as $i => $code) {
            self::execute('UPDATE playlist SET yt_code = ? WHERE id = ?', [$code, $tracks[$i]]);
        }
        $this->track($alice);
        self::execute("UPDATE sessions SET nom = 'Été 2026' WHERE id = (SELECT fk_session FROM playlist WHERE id = ?)", [$tracks[0]]);
        $song = $this->directory . '/a.mp3';
        file_put_contents($song, 'ID3 audio');
        $this->succeed(['login', Server::instance()->url, 'alice@example.com', '--stdin'], self::PASSWORD);

        $this->refuse(['cd', 'hiver'], 'Été 2026');
        self::assertSame("/Été 2026\n", $this->succeed(['cd', 'ete']));
        $this->refuse(['upload', 'benabar', $song], 'précise le numéro');
        self::assertStringContainsString('papillon', $this->succeed(['upload', "l'effet", $song]));
        $this->refuse(['rm', 'papillon'], $tracks[1] . '  Bénabar');
        self::assertCount(1, self::storedFiles());

        self::assertSame([$tracks[0], $tracks[2]], array_map('strval', array_column($this->json(['ls', '--missing']), 'id')));
        self::assertCount(3, $this->json(['ls', '/', '--missing']));
        self::assertCount(4, $this->json(['ls', '--all']));
        self::assertSame([], $this->json(['ls', '--all', '--requested']));
        self::execute("INSERT INTO audio_files (id, fk_user, yt_code, updated_at) SELECT ?, ?, yt_code, 0 FROM playlist WHERE id = ?", [uuid7(), $alice, $tracks[2]]);
        self::assertSame([$tracks[2]], array_map('strval', array_column($this->json(['ls', '--requested']), 'id')));
        self::assertContains([1, 1, 3], array_map(static fn (array $row): array => [$row['ready'], $row['requested'], $row['total']], $this->json(['ls', '/'])));
        self::assertStringContainsString('DEMANDÉS', $this->succeed(['ls', '/']));
        self::assertStringContainsString('ADRESSE', $this->succeed(['ls']));

        foreach ([
            [['foo'], 'Commande inconnue : foo'],
            [['upload', '2'], 'Il manque <fichier>. Usage : jb upload <titre> <fichier>'],
            [['rm'], 'Il manque <titre>'],
            [['cd', 'Été', '2026'], 'guillemets'],
            [['ls', '--jsno'], 'Option inconnue : --jsno'],
            [['ls', '--replace'], 'ne va pas avec « jb ls »'],
            [['ls', '--all=1'], 'n’attend pas de valeur'],
            [['ls', 'ete', '--all'], 'Choisis entre'],
        ] as [$args, $message]) {
            $result = $this->jukebox($args);
            self::assertSame(2, $result['code'], $result['out']);
            self::assertStringContainsString($message, $result['out']);
        }
        self::assertStringContainsString('--replace', $this->succeed(['upload', '--help']));
        self::assertStringContainsString('jb cd 2', $this->succeed([]));
    }

    #[TestDox('bin/jb status : compte, place, état du secret, et échec si la connexion est perdue')]
    public function testToolStatus(): void
    {
        $alice = $this->createAllowedUser('alice');
        $track = (string) $this->track($alice);
        $song = $this->directory . '/a.mp3';
        file_put_contents($song, 'ID3 audio');
        $this->refuse(['status'], 'Pas connecté');
        $this->succeed(['login', Server::instance()->url, 'alice@example.com', '--stdin'], self::PASSWORD);

        $status = $this->json(['status']);
        self::assertSame(['alice@example.com', $alice, 0, 1000 * 1024 * 1024, 'none'], [$status['email'], $status['user_id'], $status['used'], $status['quota'], $status['secret']['state']]);
        $this->succeed(['upload', $track, $song]);
        $status = $this->json(['status']);
        self::assertSame([9 + 32, 'ok'], [$status['used'], $status['secret']['state']]);
        self::assertStringContainsString('sur 1000,0 Mo (0 %)', $this->succeed(['status']));

        file_put_contents($status['secret']['path'], str_repeat('0', 64));
        self::assertSame('different', $this->json(['status'])['secret']['state']);
        unlink($status['secret']['path']);
        self::assertSame('missing', $this->json(['status'])['secret']['state']);

        self::execute('DELETE FROM api_tokens');
        $this->refuse(['status'], 'Connexion expirée');
    }

    #[TestDox('bin/jb --json : un résultat JSON seul sur la sortie standard, avec l’adresse YouTube')]
    public function testToolJson(): void
    {
        $alice = $this->createAllowedUser('alice');
        $track = $this->track($alice);
        $playlist = (int) self::rows('SELECT fk_session FROM playlist WHERE id = ?', [$track])[0]['fk_session'];
        $url = 'https://www.youtube.com/watch?v=' . self::CODE;
        $song = $this->directory . '/a.mp3';
        file_put_contents($song, 'ID3 audio');

        $site = Server::instance()->url . '/';
        self::assertSame(['site' => $site, 'email' => 'alice@example.com', 'user_id' => $alice], $this->json(['login', $site, 'alice@example.com', '--stdin'], self::PASSWORD));
        self::assertSame([], $this->json(['list']));
        self::assertSame([['id' => $playlist, 'name' => 'Ma playlist', 'ready' => 0, 'requested' => 0, 'total' => 1]], $this->json(['ls']));
        self::assertSame(['id' => $playlist, 'name' => 'Ma playlist'], $this->json(['cd', (string) $playlist]));
        self::assertStringContainsString($url, $this->succeed(['ls']));
        self::assertStringContainsString($url, $this->succeed(['list', '--all']));

        $expected = ['id' => $track, 'playlist_id' => $playlist, 'playlist' => 'Ma playlist', 'title' => 'Titre ' . self::CODE, 'yt_code' => self::CODE, 'status' => null, 'size' => 0, 'url' => $url];
        self::assertSame([$expected], $this->json(['ls']));
        // Premier envoi : l’avis de création du secret ne se mêle pas au JSON.
        $ready = ['status' => 'ready', 'size' => 9 + 32] + $expected;
        self::assertEquals($ready, $this->json(['upload', (string) $track, $song]));
        self::assertEquals([$ready], $this->json(['list']));
        self::assertEquals([['status' => 'pending'] + $expected], $this->json(['rm', (string) $track]));
        self::assertSame([], $this->json(['devices']));
        self::assertSame(['reset' => true], $this->json(['reset', '--yes']));
        self::execute('UPDATE playlist SET yt_code = NULL WHERE id = ?', [$track]);
        self::assertNull($this->json(['ls'])[0]['url']);
        self::assertSame(['id' => null, 'name' => '/'], $this->json(['cd']));
        self::assertSame(['site' => $site, 'email' => 'alice@example.com'], $this->json(['logout']));
    }

    #[TestDox('bin/jb refuse un site en HTTP')]
    public function testToolHttp(): void
    {
        $this->refuse(['login', 'http://jukebox.example.com', 'a@example.com', '--stdin'], 'https');
    }
}
