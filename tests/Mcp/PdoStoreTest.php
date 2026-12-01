<?php

declare(strict_types=1);

namespace Noirapi\Tests\Mcp;

use Noirapi\Config;
use Noirapi\Lib\Mcp\OAuth\DeviceCode;
use Noirapi\Lib\Mcp\OAuth\PdoDeviceStore;
use Noirapi\Lib\Mcp\OAuth\PdoStore;
use Noirapi\Lib\Model;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The SQL Store on SQLite (the same statements as on MySQL): apps, codes, connections, rotation, revocation, device
 * codes.
 */
#[CoversClass(PdoStore::class)]
#[CoversClass(PdoDeviceStore::class)]
final class PdoStoreTest extends TestCase
{
    private string $file = '';

    #[Override]
    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'mcp-store-');
        unlink($this->file);
        Config::set('db', ['sqlite' => ['dsn' => $this->file]]);
        Model::flushPdoCache();
        $pdo = new Model()->db->getConnection()->getPDO();
        $pdo->exec('CREATE TABLE oauth_clients (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id TEXT NOT NULL UNIQUE,'
            . ' secret_hash TEXT, auth_method TEXT NOT NULL, name TEXT NOT NULL, redirect_uris TEXT NOT NULL,'
            . ' created_at TEXT NOT NULL, approved_at TEXT, fetched_at TEXT)');
        $pdo->exec('CREATE TABLE oauth_codes (code_hash TEXT PRIMARY KEY, client_id INTEGER NOT NULL, user_id TEXT NOT'
            . ' NULL, redirect_uri TEXT NOT NULL, challenge TEXT NOT NULL, scope TEXT NOT NULL, resource TEXT NOT NULL,'
            . ' expires_at TEXT NOT NULL, data TEXT)');
        $pdo->exec('CREATE TABLE oauth_grants (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER NOT NULL,'
            . ' user_id TEXT NOT NULL, scope TEXT NOT NULL, resource TEXT NOT NULL, access_hash TEXT NOT NULL UNIQUE,'
            . ' access_expires TEXT NOT NULL, refresh_hash TEXT NOT NULL UNIQUE, refresh_expires TEXT NOT NULL,'
            . ' created_at TEXT NOT NULL, used_at TEXT, data TEXT)');
        $pdo->exec('CREATE TABLE oauth_devices (device_hash TEXT PRIMARY KEY, user_code_hash TEXT NOT NULL UNIQUE,'
            . ' client_id INTEGER NOT NULL, scope TEXT NOT NULL, resource TEXT NOT NULL, ip TEXT NOT NULL,'
            . ' created_at TEXT NOT NULL, expires_at TEXT NOT NULL, poll_interval INTEGER NOT NULL DEFAULT 5,'
            . ' polled_at TEXT, status TEXT NOT NULL DEFAULT \'pending\', user_id TEXT, data TEXT)');
    }

    #[Override]
    protected function tearDown(): void
    {
        Model::flushPdoCache();
        Config::set('db', null);
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testClientsCodesAndConnections(): void
    {
        $store = new PdoStore();
        $registered = $store->registerClient('App', ['https://a.example/cb'], 'client_secret_basic');
        $client = $store->client($registered['client_id']);
        self::assertNotNull($client);
        self::assertSame(['https://a.example/cb'], $client->redirectUris);
        self::assertTrue($client->secretMatches($registered['secret']));
        self::assertFalse($client->secretMatches('wrong'));
        self::assertNull($client->fetchedAt);

        $document = $store->saveDocumentClient('https://d.example/m.json', 'Doc', ['https://d.example/cb']);
        self::assertSame('none', $document->authMethod);
        self::assertNotNull($document->fetchedAt);
        self::assertSame($document->id, $store->saveDocumentClient('https://d.example/m.json', 'Doc 2', [])->id);
        self::assertSame('Doc 2', $store->client('https://d.example/m.json')?->name);

        $code = ['client' => $client->id, 'subject' => '42', 'redirect_uri' => 'https://a.example/cb',
            'challenge' => 'c', 'scope' => 's', 'resource' => 'https://r.test/mcp'];
        $store->addCode('h1', $code, 300);
        self::assertSame($code + ['data' => []], $store->takeCode('h1'), 'no data: []');
        self::assertNull($store->takeCode('h1'), 'single use');
        $store->addCode('h2', $code, -1);
        self::assertNull($store->takeCode('h2'), 'expired');

        $store->createGrant($client->id, '42', 's', 'https://r.test/mcp https://r.test/api', 'a1', 'r1', 3600, 86_400);
        $grant = $store->grantByAccess('a1');
        self::assertSame(['42', 's', ['https://r.test/mcp', 'https://r.test/api']], [$grant?->subject, $grant?->scope,
            $grant?->resources()]);
        self::assertSame([$client->clientId, 'App'], [$grant?->client, $grant?->clientName], 'the app, joined');
        self::assertSame($grant?->id, $store->grantByRefresh('r1')?->id);
        self::assertSame($client->clientId, $store->grantByRefresh('r1')?->client);
        self::assertNotNull($grant);
        $store->touch($grant);
        self::assertTrue($store->rotate($grant->id, 'r1', 'a2', 'r2', 3600, 86_400));
        self::assertFalse($store->rotate($grant->id, 'r1', 'a3', 'r3', 3600, 86_400), 'the old refresh token lost');
        self::assertNull($store->grantByAccess('a1'));
        self::assertSame('App', $store->grants('42')[0]->clientName);

        $store->revoke('r2', $client->id + 99);
        self::assertNotNull($store->grantByAccess('a2'), 'only the app holding the token revokes it');
        $store->revoke('r2', $client->id);
        self::assertNull($store->grantByAccess('a2'));

        $store->addCode('h3', ['data' => ['companies' => [3, 7]]] + $code, 300);
        self::assertSame(['companies' => [3, 7]], $store->takeCode('h3')['data'] ?? null);

        $store->createGrant($client->id, '42', 's', 'https://r.test/mcp', 'a4', 'r4', 3600, 86_400, ['companies' => [3]]);
        self::assertSame(['companies' => [3]], $store->grantByAccess('a4')?->data);
        self::assertTrue($store->rotate($store->grantByAccess('a4')->id ?? 0, 'r4', 'a5', 'r5', 3600, 86_400));
        self::assertSame(['companies' => [3]], $store->grantByAccess('a5')?->data, 'kept across rotation');
        self::assertSame(['companies' => [3]], $store->grants('42')[0]->data, 'listed');
        $id = $store->grants('42')[0]->id;
        self::assertFalse($store->removeGrant($id, '7'));
        self::assertTrue($store->removeGrant($id, '42'));
        self::assertSame([], $store->grants('42'));
    }

    public function testDeviceCodes(): void
    {
        $store = new PdoStore();
        $client = $store->saveDocumentClient('tvapp', 'Ledger for TV', []);
        $store = $store->devices();
        $now = time();
        $store->addDevice('d1', 'u1', new DeviceCode($client, 'tools', 'https://r.test/api', '192.0.2.10', $now, $now + 600));
        $store->addDevice('d2', 'u2', new DeviceCode($client, 'tools', 'https://r.test/api', '192.0.2.10', $now - 900, $now - 300));

        $pending = $store->pendingDevice('u1');
        self::assertSame(['Ledger for TV', 'tools', '192.0.2.10', $now, $now + 600, 5, DeviceCode::PENDING], [
            $pending?->client->name, $pending?->scope, $pending?->deviceIp, $pending?->createdAt, $pending?->expiresAt,
            $pending?->interval, $pending?->status,
        ]);
        self::assertNull($store->pendingDevice('u2'), 'expired');
        self::assertSame(DeviceCode::PENDING, $store->pollDevice('d2', $now)[0]->status ?? null, 'polls see it expired');

        $first = $store->pollDevice('d1', $now);
        self::assertNotNull($first);
        self::assertNull($first[1], 'the first poll');
        self::assertSame($now, $store->pollDevice('d1', $now + 1)[1] ?? null, 'the previous poll');
        $store->slowDevice('d1');
        self::assertSame(10, $store->pollDevice('d1', $now + 2)[0]->interval ?? null);
        self::assertFalse($store->takeDevice('d1'), 'not approved yet');

        self::assertTrue($store->approveDevice('u1', '42', 'tools:read', ['companies' => [3]]));
        self::assertFalse($store->denyDevice('u1'), 'answered once');
        self::assertNull($store->pendingDevice('u1'));
        $approved = $store->pollDevice('d1', $now + 20)[0] ?? null;
        self::assertSame([DeviceCode::APPROVED, '42', 'tools:read', ['companies' => [3]]], [$approved?->status,
            $approved?->subject, $approved?->scope, $approved?->data]);
        self::assertTrue($store->takeDevice('d1'));
        self::assertFalse($store->takeDevice('d1'), 'one use');
        self::assertNull($store->pollDevice('d1', $now));

        $store->addDevice('d3', 'u3', new DeviceCode($client, 'tools', 'https://r.test/api', '192.0.2.11', $now, $now + 600));
        self::assertTrue($store->denyDevice('u3'));
        self::assertSame(DeviceCode::DENIED, $store->pollDevice('d3', $now)[0]->status ?? null);
        self::assertFalse($store->takeDevice('d3'));
    }
}
