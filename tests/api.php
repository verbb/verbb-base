<?php

use craft\helpers\DateTimeHelper;
use craft\web\Response;
use verbb\base\api\Api;
use verbb\base\api\ApiException;
use verbb\base\api\BaseApiController;
use verbb\base\api\MemberTokens;
use yii\base\Action;
use yii\base\Module;
use yii\caching\ArrayCache;
use yii\di\ServiceLocator;
use yii\i18n\I18N;
use yii\i18n\PhpMessageSource;

// Run against a Craft 5 project's vendor directory without booting its application. This checkout's
// `src` is loaded ahead of any copy of verbb/base the project installed.
$vendorPath = getenv('VERBB_BASE_CRAFT_VENDOR') ?: dirname(__DIR__) . '/vendor';

if (!is_file($vendorPath . '/autoload.php')) {
    throw new RuntimeException('Set VERBB_BASE_CRAFT_VENDOR to a Craft 5 vendor directory.');
}

$loader = require $vendorPath . '/autoload.php';
$loader->addPsr4('verbb\\base\\', dirname(__DIR__) . '/src', true);
require $vendorPath . '/yiisoft/yii2/Yii.php';
require $vendorPath . '/craftcms/cms/src/Craft.php';

const FIXTURE_KEY = 'fixture-member-token-key-that-is-long-enough';

final class ApiFixtureRequest extends craft\web\Request
{
    public function init(): void
    {
    }
}

final class ApiFixtureApp extends ServiceLocator
{
    public string $charset = 'UTF-8';
    public string $language = 'en';
    public string $sourceLanguage = 'en';
    public ApiFixtureRequest $request;
    public ArrayCache $cache;
    public craft\db\Connection $db;

    private ?I18N $_i18n = null;

    public function __construct()
    {
        parent::__construct();

        $this->cache = new ArrayCache();
        $this->db = new craft\db\Connection(['dsn' => 'sqlite::memory:']);
    }

    public function getRequest(): ApiFixtureRequest
    {
        return $this->request;
    }

    public function getCache(): ArrayCache
    {
        return $this->cache;
    }

    public function getDb(): craft\db\Connection
    {
        return $this->db;
    }

    public function getConfig(): object
    {
        return new class {
            public function getGeneral(): object
            {
                return (object)['trustedHosts' => ['any']];
            }
        };
    }

    public function getI18n(): I18N
    {
        // Made on first use, because a message source reads the app's source language as it's made.
        return $this->_i18n ??= new I18N(['translations' => ['*' => ['class' => PhpMessageSource::class, 'basePath' => sys_get_temp_dir()]]]);
    }

    public function getTimeZone(): string
    {
        return 'UTC';
    }

    public function getErrorHandler(): object
    {
        return new class {
            public function logException(Throwable $e): void
            {
                throw $e;
            }
        };
    }
}

final class ApiFixtureApi extends Api
{
    public array $keys = [FIXTURE_KEY];

    public function memberTokenKeys(): array
    {
        return $this->keys;
    }
}

final class ApiFixtureController extends BaseApiController
{
    public ApiFixtureApi $fixtureApi;

    public function read(bool $cachesItself = false, ?callable $read = null): Response
    {
        return $this->publicRead($read ?? fn(): array => ['apiVersion' => 1, 'status' => 'ok', 'data' => ['site' => 'a']], $cachesItself);
    }

    protected function api(): Api
    {
        return $this->fixtureApi;
    }
}

function fixtureAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fixtureRequest(string $method = 'GET', array $headers = [], string $body = ''): ApiFixtureRequest
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

    $request = new ApiFixtureRequest();
    $request->setRawBody($body);

    foreach ($headers as $name => $value) {
        $request->getHeaders()->set($name, $value);
    }

    Craft::$app->request = $request;

    return $request;
}

function fixtureRead(ApiFixtureApi $api, array $headers = [], bool $cachesItself = false, ?callable $read = null): Response
{
    $request = fixtureRequest('GET', $headers);
    $controller = new ApiFixtureController('api', new Module('fixture'), [
        'request' => $request,
        'response' => new Response(),
    ]);
    $controller->fixtureApi = $api;
    $controller->action = new Action('reviews', $controller);

    return $controller->read($cachesItself, $read);
}

function fixtureSigned(string $route = 'fixture/api/reviews', string $key = FIXTURE_KEY, ?string $nonce = null): array
{
    return ['X-Fixture-Signature' => MemberTokens::signatureHeader($key, 'GET', $route, '', nonce: $nonce)];
}

function fixtureErrorCode(Response $response): ?string
{
    return $response->data['errors'][0]['code'] ?? null;
}

$app = new ApiFixtureApp();
Craft::$app = $app;
Yii::$app = $app;
$app->db->createCommand('CREATE TABLE fixture_member_token_nonces (nonceHash char(64) NOT NULL PRIMARY KEY, dateCreated datetime NOT NULL)')->execute();
DateTimeHelper::pause(new DateTime('2026-12-07 10:00:10', new DateTimeZone('UTC')));

$api = new ApiFixtureApi(['handle' => 'fixture', 'name' => 'Fixture']);

// A public read is shared, and varies by the headers Craft picks the site from.
$response = fixtureRead($api);
$headers = $response->getHeaders();
fixtureAssert($response->getStatusCode() === 200, 'A public read must succeed.');
fixtureAssert($headers->get('Cache-Control') === 'public, max-age=0, s-maxage=60, must-revalidate', 'A public read must be shareable.');
fixtureAssert($headers->get('CDN-Cache-Control') !== null, 'A public read must tell a CDN how long to keep it.');
fixtureAssert($headers->get('Vary') === 'X-Fixture-Api-Version, X-Craft-Site, X-Craft-Site-Token', 'A public read must vary on the API version and the site headers.');

// A site named in a header must never reach a cache that keys on the URL alone.
foreach (['X-Craft-Site' => 'siteB', 'X-Craft-Site-Token' => 'signed-site-token'] as $name => $value) {
    $headers = fixtureRead($api, [$name => $value])->getHeaders();
    fixtureAssert($headers->get('Cache-Control') === 'private, no-cache', "A read with $name must not be shared.");
    fixtureAssert($headers->get('CDN-Cache-Control') === null, "A read with $name must not tell a CDN to keep it.");
}

/** Asserts whether `$count` is refused as rate limited. */
function fixtureRateLimited(bool $expected, callable $count, string $message): void
{
    $refused = false;

    try {
        $count();
    } catch (ApiException $e) {
        $refused = $e->errorCode === 'rate_limited';
    }

    fixtureAssert($refused === $expected, $message);
}

// Built reads from one address stop at the per-address limit.
$api = new ApiFixtureApi(['handle' => 'fixture', 'name' => 'Fixture']);
$app->cache->flush();

for ($i = 1; $i <= Api::PUBLIC_READS_PER_MINUTE; $i++) {
    fixtureAssert(fixtureRead($api)->getStatusCode() === 200, "Built read $i must be within the limit.");
}

$response = fixtureRead($api);
fixtureAssert($response->getStatusCode() === 429 && fixtureErrorCode($response) === 'rate_limited', 'A built read past the limit must be refused.');

// A limit with a key counts for that key, whatever address its requests come from.
fixtureRateLimited(false, fn() => $api->rateLimit('built', Api::PUBLIC_READS_PER_MINUTE, 'user:1'), 'A keyed limit must not count the address.');
$api->rateLimit('members', 1, 'user:1');
fixtureRateLimited(true, fn() => $api->rateLimit('members', 1, 'user:1'), 'A key past its limit must be refused.');
fixtureRateLimited(false, fn() => $api->rateLimit('members', 1, 'user:2'), 'Another key at the same address must have its own limit.');

// The site's own server signs its reads and isn't held to that address's limit.
$response = fixtureRead($api, fixtureSigned());
fixtureAssert($response->getStatusCode() === 200, 'A signed read must not be counted against the per-address limit.');
fixtureAssert($api->isSignedRead(), 'A signed read must be recognised.');
fixtureAssert($response->getHeaders()->get('Cache-Control') === 'public, max-age=0, s-maxage=60, must-revalidate', 'A signed read is public data and stays shareable.');

// A plugin that caches the answer itself counts misses through `Api::limitPublicRead(true)`, which a
// signed read skips too.
$response = fixtureRead($api, fixtureSigned(), true, function() use ($api): array {
    $api->limitPublicRead(true);

    return ['apiVersion' => 1, 'status' => 'ok'];
});
fixtureAssert($response->getStatusCode() === 200, 'A signed read must skip the limit a plugin applies on a cache miss.');

// The exemption ends with the signed read.
$response = fixtureRead($api);
fixtureAssert($response->getStatusCode() === 429 && !$api->isSignedRead(), 'An unsigned read after a signed one must be counted again.');

// A nonce works once.
$nonce = 'fixture-nonce-0000000001';
fixtureAssert(fixtureRead($api, fixtureSigned(nonce: $nonce))->getStatusCode() === 200, 'A fresh nonce must be accepted.');
$response = fixtureRead($api, fixtureSigned(nonce: $nonce));
fixtureAssert($response->getStatusCode() === 401 && fixtureErrorCode($response) === 'signature_invalid', 'A replayed signed read must be refused.');
fixtureAssert(!$api->isSignedRead(), 'A refused signature must not leave the exemption in place.');

// A signature for another action, with another key, or with no key set, is refused.
$response = fixtureRead($api, fixtureSigned('fixture/api/summary'));
fixtureAssert(fixtureErrorCode($response) === 'signature_invalid', 'A signature for another action must be refused.');
$response = fixtureRead($api, fixtureSigned(key: str_repeat('x', 40)));
fixtureAssert(fixtureErrorCode($response) === 'signature_invalid', 'A signature with another key must be refused.');
$response = fixtureRead($api, ['X-Fixture-Signature' => 'garbage']);
fixtureAssert(fixtureErrorCode($response) === 'signature_invalid', 'A malformed signature must be refused.');

$unkeyed = new ApiFixtureApi(['handle' => 'fixture', 'name' => 'Fixture', 'keys' => []]);
$response = fixtureRead($unkeyed, fixtureSigned());
fixtureAssert(fixtureErrorCode($response) === 'signature_invalid', 'A signed read must be refused when no Member Token Key is set.');

// Bad signatures count against the address's read limit, so they can't be sent without limit.
$api = new ApiFixtureApi(['handle' => 'fixture', 'name' => 'Fixture']);
$app->cache->flush();

for ($i = 1; $i <= Api::CACHED_READS_PER_MINUTE; $i++) {
    fixtureRead($api, ['X-Fixture-Signature' => 'garbage']);
}

$response = fixtureRead($api, ['X-Fixture-Signature' => 'garbage']);
fixtureAssert(fixtureErrorCode($response) === 'rate_limited', 'Bad signatures past the read limit must be refused as rate limited.');

// Signed server requests with a JSON body still verify as before.
$api = new ApiFixtureApi(['handle' => 'fixture', 'name' => 'Fixture']);
$body = '{"user":{"id":1}}';
$request = fixtureRequest('POST', ['X-Fixture-Signature' => MemberTokens::signatureHeader(FIXTURE_KEY, 'POST', 'fixture/api/member-token', $body)], $body);
fixtureAssert($api->getMemberTokens()->verifySignedRequest($request, 'fixture/api/member-token') === ['user' => ['id' => 1]], 'A signed request must return its JSON body.');

$request = fixtureRequest('POST', ['X-Fixture-Signature' => MemberTokens::signatureHeader(FIXTURE_KEY, 'POST', 'fixture/api/member-token', '')]);

try {
    $api->getMemberTokens()->verifySignedRequest($request, 'fixture/api/member-token');
    throw new RuntimeException('A signed request without a JSON body must be refused.');
} catch (ApiException $e) {
    fixtureAssert($e->errorCode === 'invalid_request', 'A signed request without a JSON body must be refused as invalid.');
}

DateTimeHelper::resume();

echo "Data API fixture passed.\n";
