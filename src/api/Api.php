<?php
namespace verbb\base\api;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use craft\web\Request;

use yii\base\InvalidConfigException;
use yii\base\UserException;
use yii\web\HttpException;

use stdClass;
use Throwable;

/**
 * The shared half of a plugin's data API (`<handle>/api/*`): its API version and headers, the JSON for
 * errors, per-address rate limits, `operationId` replay, signed cursors, and the sign-in tiers and member
 * tokens for front ends on other sites.
 *
 * A plugin registers a subclass as a component with its `handle`, `name` and `version`, and overrides the
 * methods that depend on its own settings, such as `allowedOrigins()` and `memberTokenKeys()`, or on its
 * own exceptions, such as `errorFor()`. `BaseApiController` uses it for every action.
 */
class Api extends Component
{
    // Constants
    // =========================================================================

    // A write's result is remembered this long against its `operationId`.
    public const REPLAY_DURATION = 600;

    // Public reads built fresh, and all public reads including ones answered from a cache, per minute
    // from one address.
    public const PUBLIC_READS_PER_MINUTE = 120;
    public const CACHED_READS_PER_MINUTE = 1200;

    public const CURSOR_VERSION = 1;
    public const CURSOR_MAX_LENGTH = 512;

    // Member Token Keys shorter than this are ignored, as a guessable key would let anyone mint tokens.
    public const MIN_MEMBER_TOKEN_KEY_LENGTH = 32;

    // Error codes every plugin's API shares, by category. A plugin adds its own in `$errorCategories`.
    public const ERROR_CATEGORIES = [
        'validation_failed' => 'validation',
        'protection_required' => 'protection',
        'protection_expired' => 'protection',
        'protection_unavailable' => 'protection',
        'challenge_failed' => 'protection',
        'possible_spam' => 'protection',
        'rate_limited' => 'rate',
        'sign_in_required' => 'auth',
        'token_expired' => 'auth',
        'token_revoked' => 'auth',
        'session_expired' => 'auth',
        'origin_not_allowed' => 'auth',
        'csrf_failed' => 'auth',
        'signature_invalid' => 'auth',
        'user_not_eligible' => 'auth',
        'forbidden' => 'policy',
        'not_found' => 'state',
        'conflict' => 'state',
        'server_error' => 'server',
        'invalid_request' => 'request',
        'invalid_cursor' => 'request',
        'method_not_allowed' => 'request',
        'unsupported_api_version' => 'request',
    ];

    // Errors a client can recover from by trying again, perhaps after fixing the request or waiting.
    public const RECOVERABLE_ERRORS = ['validation_failed', 'protection_required', 'protection_expired', 'protection_unavailable', 'rate_limited', 'csrf_failed', 'token_expired', 'session_expired', 'conflict'];


    // Properties
    // =========================================================================

    /** The plugin's handle, such as `comments`, which names its cache keys, actions and translations. */
    public string $handle = '';

    /** The plugin's name as its headers spell it, such as `Comments` for `X-Comments-Api-Version`. */
    public string $name = '';

    /** The API version, which changes only when the JSON changes incompatibly. */
    public int $version = 1;

    /** The prefix for the plugin's member token tables, such as `helpdesk` for `{{%helpdesk_member_tokens}}`. Defaults to the handle without hyphens. */
    public ?string $tablePrefix = null;

    /** The start of every member token, such as `cmt_`. Defaults to the first three letters of the table prefix and an underscore. */
    public ?string $tokenPrefix = null;

    /** The translation category for the API's messages. Defaults to the handle. */
    public ?string $translationCategory = null;

    /** The plugin's own error codes and their categories, added to `ERROR_CATEGORIES`. */
    public array $errorCategories = [];

    /** The plugin's own recoverable error codes, added to `RECOVERABLE_ERRORS`. */
    public array $recoverableErrors = [];

    private ?SignIn $_signIn = null;
    private ?MemberTokens $_memberTokens = null;
    private bool $_signedRead = false;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        if ($this->handle === '' || $this->name === '' || !preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $this->name)) {
            throw new InvalidConfigException('A data API needs a handle and a header name made of letters and numbers.');
        }
    }

    public function getVersionHeader(): string
    {
        return 'X-' . $this->name . '-Api-Version';
    }

    public function getProfileHeader(): string
    {
        return 'X-' . $this->name . '-Profile';
    }

    public function getSessionHeader(): string
    {
        return 'X-' . $this->name . '-Session';
    }

    public function getSignatureHeader(): string
    {
        return 'X-' . $this->name . '-Signature';
    }

    /**
     * The sign-in tiers for this API's viewer reads and writes.
     */
    public function getSignIn(): SignIn
    {
        return $this->_signIn ??= new SignIn(['api' => $this]);
    }

    /**
     * Member tokens for this API, stored in the tables `createMemberTokens()` names.
     */
    public function getMemberTokens(): MemberTokens
    {
        return $this->_memberTokens ??= $this->createMemberTokens();
    }

    /**
     * A message in the API's translation category.
     */
    public function t(string $message, array $params = []): string
    {
        return Craft::t($this->translationCategory ?? $this->handle, $message, $params);
    }

    /**
     * Front ends on other origins that may use the API, keyed by canonical origin. None by default, so
     * cross-origin access stays off until a plugin lists origins from its settings.
     */
    public function allowedOrigins(): array
    {
        return [];
    }

    public function allowedOrigin(?string $origin): ?AllowedOrigin
    {
        if ($origin === null) {
            return null;
        }

        return $this->allowedOrigins()[$origin] ?? null;
    }

    /**
     * The keys a site's own server signs member token requests with, current first, as the plugin's
     * settings hold them. Empty turns signed requests off. `signingKeys()` drops any that aren't usable.
     */
    public function memberTokenKeys(): array
    {
        return [];
    }

    /**
     * The usable keys from `memberTokenKeys()`: strings of at least `MIN_MEMBER_TOKEN_KEY_LENGTH`
     * characters that aren't an unresolved `$VARIABLE`, without repeats.
     */
    final public function signingKeys(): array
    {
        $keys = [];

        foreach ($this->memberTokenKeys() as $key) {
            if (is_string($key) && strlen($key) >= static::MIN_MEMBER_TOKEN_KEY_LENGTH && !preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * The visitor's address, for rate limits and for telling guests apart. Craft's default
     * `trustedHosts` of `any` believes any forwarding header, which a client can set to anything, so
     * then this uses the connection's own address. A site that names its proxies in `trustedHosts` gets
     * the forwarded address. A plugin that uses Protect overrides it with Protect's `Ip::clientIp()`.
     */
    public function clientIp(): ?string
    {
        $request = Craft::$app->getRequest();

        if (!$request instanceof Request) {
            return null;
        }

        $trustedHosts = Craft::$app->getConfig()->getGeneral()->trustedHosts;
        $trustsAny = in_array('any', $trustedHosts, true) || array_key_exists('any', $trustedHosts);

        return $trustsAny ? $request->getRemoteIP() : $request->getUserIP();
    }

    /**
     * A new secret for a guest on another site, which their guest session token carries. A plugin with
     * its own guest identity returns that identity's token.
     */
    public function newGuestSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Who's making a request, for remembering a write's result: a member by their ID, a guest on
     * another site by their session token, a guest here by their CSRF cookie or session, and last by
     * their address. A plugin with its own guest cookie extends it.
     */
    public function actorKey(): string
    {
        $user = Craft::$app->getUser()->getIdentity();

        if ($user instanceof User) {
            return 'user:' . $user->id;
        }

        $request = Craft::$app->getRequest();

        if (!$request instanceof Request) {
            return 'console';
        }

        $signIn = $this->getSignIn()->current();

        if ($signIn && $signIn->usesHeaderToken()) {
            return $signIn->guestSecret !== null
                ? 'guest:' . hash('sha256', $signIn->guestSecret)
                : 'ip:' . hash('sha256', (string)$this->clientIp());
        }

        $csrf = $request->enableCsrfCookie ? $request->getCookies()->getValue($request->csrfParam) : null;

        if (is_string($csrf) && $csrf !== '') {
            return 'csrf:' . hash('sha256', $csrf);
        }

        $session = Craft::$app->has('session') ? Craft::$app->getSession() : null;

        if ($session && ($session->getIsActive() || $session->getHasSessionId())) {
            return 'session:' . hash('sha256', (string)$session->getId());
        }

        return 'ip:' . hash('sha256', (string)$this->clientIp());
    }

    /**
     * A per-address limit of `$limit` requests a minute for one kind of request. IPv6 addresses are
     * counted by their /64, which is what one visitor usually has. The address comes from `clientIp()`.
     *
     * With `$key`, requests are counted for it instead, whatever address they come from. Use something that
     * only the person signed in can have, such as `user:12`, so members who share an address each have their
     * own limit.
     */
    public function rateLimit(string $bucket, int $limit, ?string $key = null): void
    {
        $counted = $key ?? $this->_addressKey();

        if ($counted === null) {
            return;
        }

        $cache = Craft::$app->getCache();
        $key = $this->handle . ':api:rate:' . $bucket . ':' . hash('sha256', $counted) . ':' . intdiv(DateTimeHelper::currentTimeStamp(), 60);
        $count = (int)$cache->get($key) + 1;
        $cache->set($key, $count, 60);

        if ($count > $limit) {
            throw new ApiException($this->t('Please wait before trying again.'), 'rate_limited', 429, retryAfter: 60 - DateTimeHelper::currentTimeStamp() % 60);
        }
    }

    /**
     * Count a public read against its address. `$built` is a read that had to be built, which the
     * stricter `PUBLIC_READS_PER_MINUTE` covers. Every public read, including ones answered from a
     * cache, counts against the looser `CACHED_READS_PER_MINUTE`, so a site's own server rendering many
     * pages from one address isn't refused while the cache answers it. A read signed by the site's own
     * server isn't counted at all.
     */
    public function limitPublicRead(bool $built = false): void
    {
        if ($this->_signedRead) {
            return;
        }

        $this->rateLimit($built ? 'built' : 'reads', $built ? static::PUBLIC_READS_PER_MINUTE : static::CACHED_READS_PER_MINUTE);
    }

    /**
     * Check whether a public read is signed with the Member Token Key, as a signed request with an
     * empty body for `$route`. A front end that renders on its own server makes every visitor's reads
     * from that server's address, which would soon use up a per-address limit, so a signed read isn't
     * counted against one. A read without a signature returns false, and one with a bad signature is
     * refused with `signature_invalid`.
     */
    public function verifySignedRead(Request $request, string $route): bool
    {
        // Reset first, so a refused signature never leaves an earlier read's exemption in place.
        $this->_signedRead = false;

        if (!$request->getHeaders()->has($this->getSignatureHeader())) {
            return false;
        }

        $this->getMemberTokens()->verifySignature($request, $route);

        return $this->_signedRead = true;
    }

    /**
     * Whether the current public read was signed by the site's own server, so per-address limits
     * leave it out.
     */
    public function isSignedRead(): bool
    {
        return $this->_signedRead;
    }

    /**
     * Carry out a write once per `operationId`. The result is remembered for ten minutes against the
     * person making it and the kind of write, and a repeat returns it with `true` for replayed instead
     * of acting twice, which covers double clicks, retries after a dropped connection and two copies of
     * the script. REST and GraphQL each keep their own, because their answers differ in shape. Failures
     * aren't remembered, so a retry after one is carried out.
     */
    public function once(string $name, mixed $operationId, callable $write, string $transport = 'rest'): array
    {
        if (!is_string($operationId) || !preg_match('/^[A-Za-z0-9_-]{8,128}$/', $operationId)) {
            $message = $this->t('Every change needs an operation ID.');

            throw new ApiException($message, 'validation_failed', 422, ['operationId' => [$message]]);
        }

        $key = $this->handle . ':api:operation:' . hash('sha256', implode('|', [$this->actorKey(), $transport, $name, $operationId]));
        $cache = Craft::$app->getCache();
        $mutex = Craft::$app->getMutex();

        // Two copies of the same write arriving together wait for each other rather than both acting.
        $locked = $mutex->acquire($key, 10);

        try {
            $replay = $cache->get($key);

            if (is_array($replay) && array_key_exists('result', $replay)) {
                return [$replay['result'], true];
            }

            $result = $write();
            $cache->set($key, ['result' => $result], static::REPLAY_DURATION);

            return [$result, false];
        } finally {
            if ($locked) {
                $mutex->release($key);
            }
        }
    }

    /**
     * An opaque cursor for the next page of `$list`, signed with Craft's security key so a client can't
     * change it. The payload names where the page ends, by the list's unique ordering key. The list is
     * bound with the plugin's handle, so another plugin's cursor for a list of the same name is refused.
     */
    public function encodeCursor(string $list, array $payload): string
    {
        $signed = Craft::$app->getSecurity()->hashData(Json::encode(['v' => static::CURSOR_VERSION, 'l' => $this->handle . ':' . $list, 'p' => $payload]));

        return rtrim(strtr(base64_encode($signed), '+/', '-_'), '=');
    }

    /**
     * The payload of a cursor for `$list`. A cursor that's been changed, is from another list or another
     * cursor version is refused with `invalid_cursor`.
     */
    public function decodeCursor(string $list, mixed $cursor, ?string $message = null): array
    {
        $invalid = new ApiException($message ?? $this->t('That page link isn’t valid any more. Load the list again.'), 'invalid_cursor', 400);

        if (!is_string($cursor) || $cursor === '' || strlen($cursor) > static::CURSOR_MAX_LENGTH) {
            throw $invalid;
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        $json = $decoded !== false ? Craft::$app->getSecurity()->validateData($decoded) : false;
        $data = is_string($json) ? Json::decodeIfJson($json) : null;

        if (!is_array($data) || ($data['v'] ?? null) !== static::CURSOR_VERSION || ($data['l'] ?? null) !== $this->handle . ':' . $list || !is_array($data['p'] ?? null)) {
            throw $invalid;
        }

        return $data['p'];
    }

    /**
     * Turn an exception into the API's error, with its code and status. A plugin maps its own
     * exceptions first and passes the rest here.
     */
    public function errorFor(Throwable $e): ApiException
    {
        return match (true) {
            $e instanceof ApiException => $e,
            $e instanceof HttpException => match (true) {
                $e->statusCode === 401 => new ApiException($e->getMessage(), 'sign_in_required', 401),
                $e->statusCode === 403 => new ApiException($e->getMessage(), 'forbidden', 403),
                $e->statusCode === 404 => new ApiException($this->t('This can’t be shown.'), 'not_found', 404),
                $e->statusCode === 405 => new ApiException($e->getMessage(), 'method_not_allowed', 405),
                $e->statusCode === 429 => new ApiException($e->getMessage(), 'rate_limited', 429),
                $e->statusCode >= 500 => new ApiException($this->t('Something went wrong. Please try again.'), 'server_error', 500),
                default => new ApiException($e->getMessage(), 'invalid_request', 400),
            },
            $e instanceof UserException => new ApiException($e->getMessage(), 'validation_failed', 422),
            default => new ApiException($this->t('Something went wrong. Please try again.'), 'server_error', 500),
        };
    }

    public function errorCategory(string $code): string
    {
        return $this->errorCategories[$code] ?? static::ERROR_CATEGORIES[$code] ?? 'request';
    }

    public function isRecoverable(string $code): bool
    {
        return in_array($code, static::RECOVERABLE_ERRORS, true) || in_array($code, $this->recoverableErrors, true);
    }

    /**
     * The JSON for an error, as every `<handle>/api` response and GraphQL's extensions give it.
     */
    public function errorData(ApiException $error): array
    {
        return [
            'apiVersion' => $this->version,
            'status' => 'error',
            'errors' => [[
                'category' => $this->errorCategory($error->errorCode),
                'code' => $error->errorCode,
                'message' => $error->getMessage(),
                'fieldErrors' => $error->fieldErrors ?: new stdClass(),
                'recoverable' => $this->isRecoverable($error->errorCode),
                'retryAfter' => $error->retryAfter,
            ]],
        ];
    }

    /**
     * Whether Craft works out the site's URLs from the request's own host, which `X-Forwarded-Host` can
     * change. Nothing built then can be shared between visitors.
     */
    public function isHostDependent(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request && $request->isWebAliasSetDynamically;
    }

    /**
     * Whether the request names its site in an `X-Craft-Site` or `X-Craft-Site-Token` header, which
     * Craft reads before the URL. The same URL can then give another site's answer, so nothing built
     * for it can be shared by a cache that keys on the URL alone.
     */
    public function isSiteFromHeader(): bool
    {
        $request = Craft::$app->getRequest();

        if (!$request instanceof Request) {
            return false;
        }

        $headers = $request->getHeaders();

        return $headers->has('X-Craft-Site') || $headers->has('X-Craft-Site-Token');
    }


    // Protected Methods
    // =========================================================================

    /**
     * Member tokens in `{{%<tablePrefix>_member_tokens}}` and `{{%<tablePrefix>_member_token_nonces}}`,
     * which the plugin creates with `MemberTokens::createTables()`, starting with `tokenPrefix`.
     */
    protected function createMemberTokens(): MemberTokens
    {
        $tablePrefix = $this->tablePrefix ?? str_replace('-', '', $this->handle);

        return new MemberTokens([
            'api' => $this,
            'table' => '{{%' . $tablePrefix . '_member_tokens}}',
            'nonceTable' => '{{%' . $tablePrefix . '_member_token_nonces}}',
            'tokenPrefix' => $this->tokenPrefix ?? substr($tablePrefix, 0, 3) . '_',
        ]);
    }


    // Private Methods
    // =========================================================================

    /** The visitor's address as a rate limit counts it, or null when there isn't one, such as in a console command. */
    private function _addressKey(): ?string
    {
        $ipAddress = $this->clientIp();

        if (!$ipAddress) {
            return null;
        }

        $binary = @inet_pton($ipAddress);

        return $binary !== false && strlen($binary) === 16 ? bin2hex(substr($binary, 0, 8)) . '::/64' : $ipAddress;
    }
}
