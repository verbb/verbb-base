<?php
namespace verbb\base\api;

use Craft;
use craft\helpers\Json;
use craft\web\Controller;

use yii\web\Response;

use Throwable;

/**
 * The base for a plugin's data API controller, `<handle>/api/*`. Every response carries the API
 * version, and a request naming another version in the `X-<Name>-Api-Version` header is refused with
 * `unsupported_api_version` rather than answered in a format it can't read.
 *
 * The plugin's controller lists its actions in `$allowAnonymous`, its public reads in
 * `$publicActions` and its server-to-server actions in `$signedActions`, and answers each action with
 * one of the helpers below:
 *
 * - `publicRead()`: never reads who's asking, starts a session or sets a cookie, so anyone can cache
 *   it, and any origin can read it without credentials.
 * - `viewerRead()`: everything personal, under the sign-in tiers and never cached.
 * - `signedInRequest()`: a `GET` or `POST` for someone signed in, such as Editor's mentions.
 * - `serverRequest()`: from a site's own server, signed with the Member Token Key.
 * - `write()`: a change, with its CSRF token checked for cookie sign-ins and its `operationId` remembered.
 */
abstract class BaseApiController extends Controller
{
    // Properties
    // =========================================================================

    /** Reads that never look at who's asking, answered the same to every origin. */
    protected array $publicActions = [];

    /** Requests from a site's own server, signed with the Member Token Key. */
    protected array $signedActions = [];

    /** How a public read may be cached. Browsers check each time, and a CDN keeps it a minute. */
    protected string $publicCacheControl = 'public, max-age=0, s-maxage=60, must-revalidate';
    protected ?string $publicCdnCacheControl = 'max-age=60, stale-while-revalidate=300';


    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        // Writes check the CSRF token themselves, in `requireApiCsrf()`, so a refusal is the API's JSON
        // error rather than Craft's error page, and so a request signed in by a header token alone can
        // go without one. Anyone can call these actions; each one says what it needs.
        $this->enableCsrfValidation = false;
        $api = $this->api();

        // The data API is only for the site. A control panel URL would skip Craft's control panel
        // access check for anonymous actions, so it's answered as an action that doesn't exist, before
        // anything else runs.
        if ($this->request->getIsCpRequest()) {
            $this->response->format = Response::FORMAT_JSON;
            $this->errorResponse(new ApiException($api->t('This can’t be shown.'), 'not_found', 404));

            return false;
        }

        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->response->format = Response::FORMAT_JSON;
        $this->response->getHeaders()
            ->set('X-Robots-Tag', 'noindex')
            ->set('X-Content-Type-Options', 'nosniff')
            ->set($api->getVersionHeader(), (string)$api->version);

        $api->getSignIn()->reset();

        // A browser asks before sending a request another origin couldn't make with a form. The answer
        // ends here, without running the action.
        if ($this->request->getIsOptions()) {
            if (!in_array($action->id, $this->signedActions, true)) {
                $api->getSignIn()->preflight($this->request, $this->response, in_array($action->id, $this->publicActions, true));
            } else {
                $this->response->setStatusCode(204);
                $this->response->format = Response::FORMAT_RAW;
                $this->response->data = '';
            }

            return false;
        }

        return true;
    }

    public function afterAction($action, $result): mixed
    {
        // A tier 3 answer never carries a cookie, and a guest's carries their refreshed session token.
        $this->api()->getSignIn()->finish($this->response);

        return parent::afterAction($action, $result);
    }


    // Protected Methods
    // =========================================================================

    /**
     * The plugin's data API, a subclass of `Api` with its handle, name and version.
     */
    abstract protected function api(): Api;

    /**
     * Count a public read against its address before it's built. A plugin with its own limiter, such
     * as one through Protect, overrides it.
     */
    protected function limitPublicRead(): void
    {
        $this->api()->limitPublicRead();
    }

    /**
     * Count a public read that has to be built rather than answered from a cache, against the stricter
     * per-address limit. `publicRead()` calls it before building, unless the plugin caches the answer
     * itself, when it calls it on a cache miss.
     */
    protected function limitBuiltPublicRead(): void
    {
        $this->api()->limitPublicRead(true);
    }

    /**
     * Whether a public read is signed by the site's own server, which leaves it out of the per-address
     * limits. A bad signature is counted like any other read before it's refused, so it can't be used
     * to fill the log without limit.
     */
    protected function verifySignedRead(): bool
    {
        try {
            return $this->api()->verifySignedRead($this->request, $this->getRoute());
        } catch (ApiException $e) {
            $this->limitPublicRead();

            throw $e;
        }
    }

    /**
     * Build a public answer with nobody signed in, so neither the plugin nor an event handler can make
     * data everyone shares depend on who happened to ask first.
     */
    protected function asNobody(callable $build): mixed
    {
        $user = Craft::$app->has('user') ? Craft::$app->getUser() : null;
        $identity = $user?->getIdentity(false);

        if (!$identity) {
            return $build();
        }

        $user->setIdentity(null);

        try {
            return $build();
        } finally {
            $user->setIdentity($identity);
        }
    }

    /**
     * A read anyone can cache. It never looks at the session, a cookie or `Authorization`, so it can
     * answer the same for everyone, and it's limited per address so a cache is the way to serve heavy
     * traffic. `$read` returns the whole response, starting with `apiVersion` and `status`, and runs
     * with nobody signed in. Each read counts against the stricter limit for built reads, unless
     * `$cachesItself` says the plugin caches the answer and calls `limitBuiltPublicRead()` on a miss.
     * A read signed with the Member Token Key, from a front end rendering on its own server, isn't
     * counted against either limit.
     *
     * Browsers check with the server each time, through an `ETag`, while a CDN keeps it for a minute
     * and, where it reads `CDN-Cache-Control`, a few more while it fetches a fresh one. Nothing is
     * shared while Craft takes `@web` from the request's host, because a forged host header could
     * otherwise reach everyone, or when the request names its site in a header, because the same URL
     * would then give another site's answer.
     */
    protected function publicRead(callable $read, bool $cachesItself = false): Response
    {
        // The same answer for every origin, so any site can read it and one cached copy serves them
        // all. It varies by the API version a client asks for, and by the headers Craft picks the
        // site from, for caches that honour `Vary`.
        $api = $this->api();
        $headers = $this->response->getHeaders();
        $headers->set('Vary', implode(', ', [$api->getVersionHeader(), 'X-Craft-Site', 'X-Craft-Site-Token']));
        $api->getSignIn()->applyPublicCors($this->response);

        // Craft reads the signed-in user on every request, which opens the session and holds its lock.
        // Nothing here needs it, so it's released straight away.
        $this->closeSession();

        try {
            $this->requireApiGet();

            $this->checkApiVersion();

            if (!$this->verifySignedRead()) {
                $this->limitPublicRead();

                if (!$cachesItself) {
                    $this->limitBuiltPublicRead();
                }
            }

            $data = $this->asNobody($read);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }

        // Craft marks every action request as uncacheable, and an opened session adds its own headers
        // and cookie, none of which belong on a response anyone can share.
        $this->removeSessionHeaders();
        $this->response->getCookies()->removeAll();
        $headers->remove('Pragma');
        $headers->remove('Expires');

        // Most CDNs key on the URL alone and ignore `Vary`, so an answer for a site named in a header
        // is kept out of shared caches.
        if ($api->isHostDependent() || $api->isSiteFromHeader()) {
            $headers->set('Cache-Control', 'private, no-cache');
        } else {
            $headers->set('Cache-Control', $this->publicCacheControl);

            if ($this->publicCdnCacheControl !== null) {
                $headers->set('CDN-Cache-Control', $this->publicCdnCacheControl);
            }
        }

        $etag = '"' . hash('sha256', Json::encode($data)) . '"';
        $headers->set('ETag', $etag);

        if ($this->matchesEtag($etag)) {
            $this->response->setStatusCode(304);
            $this->response->format = Response::FORMAT_RAW;
            $this->response->data = '';

            return $this->response;
        }

        return $this->asJson($data);
    }

    /**
     * A read for one person, which is never stored anywhere.
     */
    protected function viewerRead(callable $read, bool $startGuestSession = false): Response
    {
        try {
            // The origin is checked first, so a listed origin can read every refusal after it.
            $signIn = $this->beginSignIn();
            $this->requireApiGet();

            $this->checkApiVersion();
            $this->api()->getSignIn()->identify($signIn, $this->request, $startGuestSession);
            $response = $this->asJson($read());
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }

        $this->noStore();

        return $response;
    }

    /**
     * A request for someone signed in that may be a `GET` or a `POST`, such as Editor's, with the CSRF
     * token checked on `$checkCsrf` for cookie sign-ins. `$forEditor` adds an error's message where
     * Editor reads it.
     */
    protected function signedInRequest(callable $handle, bool $checkCsrf, bool $forEditor = true): Response
    {
        try {
            $signIn = $this->beginSignIn();
            $this->checkApiVersion();
            $this->api()->getSignIn()->identify($signIn, $this->request);

            if ($checkCsrf) {
                $this->requireApiCsrf();
            }

            $response = $this->asJson($handle());
        } catch (Throwable $e) {
            return $this->errorResponse($e, $forEditor);
        }

        $this->noStore();

        return $response;
    }

    /**
     * A request from a site's own server, signed with the Member Token Key, whose JSON body `$handle`
     * gets. It reads no session or cookie and sets none, and carries no CORS headers.
     */
    protected function serverRequest(string $route, callable $handle, int $perMinute = 600): Response
    {
        $api = $this->api();
        $this->closeSession();

        try {
            if (!$this->request->getIsPost()) {
                throw new ApiException($api->t('This action only accepts POST requests.'), 'method_not_allowed', 405);
            }

            $this->checkApiVersion();
            // Signed requests come from a site's own server, which can make many for a busy site, but
            // not without limit.
            $api->rateLimit($route, $perMinute);
            $body = $api->getMemberTokens()->verifySignedRequest($this->request, $route);
            $response = $this->asJson([
                'apiVersion' => $api->version,
                'status' => 'ok',
                ...$handle($body),
            ]);
        } catch (Throwable $e) {
            $response = $this->errorResponse($e);
        }

        $this->noStore();
        $this->response->getCookies()->removeAll();
        $this->removeSessionHeaders();

        return $response;
    }

    /**
     * A write, with its CSRF token checked and its `operationId` remembered, so a repeat returns the
     * first result marked `replayed` rather than acting twice. Failures aren't remembered, so a retry
     * after one is carried out. `$write` gets the request body.
     */
    protected function write(string $name, callable $write): Response
    {
        $api = $this->api();

        try {
            $signIn = $this->beginSignIn();

            if (!$this->request->getIsPost()) {
                throw new ApiException($api->t('This action only accepts POST requests.'), 'method_not_allowed', 405);
            }

            $this->checkApiVersion();
            $api->getSignIn()->identify($signIn, $this->request);
            $this->requireApiCsrf();

            // A guest on another site writes as the guest their session token names, which they get
            // from the plugin's `session` read first, as a guest here gets their CSRF token.
            if ($signIn->profile === RequestProfile::CrossOriginPublic && $signIn->guestSecret === null) {
                throw new ApiException($api->t('Your session expired. Refresh the page and try again.'), 'session_expired', 401);
            }

            $body = $this->request->getBodyParams();
            [$result, $replayed] = $api->once($name, $body['operationId'] ?? null, fn(): array => [
                'apiVersion' => $api->version,
                'status' => 'ok',
                ...$write($body),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }

        $this->noStore();

        return $this->asJson([...$result, 'replayed' => $replayed]);
    }

    /**
     * The API's JSON error for an exception, with its status and `Retry-After`. Server errors are
     * logged. `$forEditor` adds the message at the top level, where Editor reads a refusal's reason.
     */
    protected function errorResponse(Throwable $e, bool $forEditor = false): Response
    {
        $api = $this->api();
        $error = $api->errorFor($e);

        if ($error->errorCode === 'server_error') {
            Craft::$app->getErrorHandler()->logException($e);
        }

        $this->noStore();

        if ($error->retryAfter !== null) {
            $this->response->getHeaders()->set('Retry-After', (string)$error->retryAfter);
        }

        $this->response->setStatusCode($error->httpStatus);
        $data = $api->errorData($error);

        if ($forEditor) {
            $data['message'] = $error->getMessage();
        }

        return $this->asJson($data);
    }

    /**
     * Check the request's profile against its origin, which also sets the answer's CORS headers.
     */
    protected function beginSignIn(): RequestSignIn
    {
        return $this->api()->getSignIn()->begin($this->request, $this->response);
    }

    /**
     * Cookie sign-ins need the CSRF token on anything that changes something, because another page
     * on the same site can make the browser send its cookies. A request identified only by a header
     * token doesn't: no other page can make the browser send that.
     */
    protected function requireApiCsrf(): void
    {
        if ($this->api()->getSignIn()->usesHeaderToken()) {
            return;
        }

        if (!$this->request->validateCsrfToken()) {
            throw new ApiException($this->api()->t('Your session expired. Refresh the page and try again.'), 'csrf_failed', 403);
        }
    }

    /**
     * The CSRF token for a cookie sign-in, or null for one by header token, which has no cookie to
     * match it against and doesn't need one.
     */
    protected function csrfData(): ?array
    {
        if ($this->api()->getSignIn()->usesHeaderToken()) {
            return null;
        }

        return [
            'name' => $this->request->csrfParam,
            'value' => $this->request->getCsrfToken(),
        ];
    }

    /**
     * Set last, because asking Craft for a CSRF token marks the response uncacheable in its own words.
     */
    protected function noStore(): void
    {
        $headers = $this->response->getHeaders();
        $headers->remove('Pragma');
        $headers->remove('Expires');
        $headers->set('Cache-Control', 'private, no-store');
    }

    protected function requireApiGet(): void
    {
        if (!$this->request->getIsGet() && !$this->request->getIsHead()) {
            throw new ApiException($this->api()->t('This action only accepts GET requests.'), 'method_not_allowed', 405);
        }
    }

    /**
     * A client naming an API version this server doesn't serve is told so, rather than sent JSON in a
     * format it can't read. A request that names none, such as from a server-side script, gets the
     * current one.
     */
    protected function checkApiVersion(): void
    {
        $api = $this->api();
        $version = $this->request->getHeaders()->get($api->getVersionHeader());

        if ($version !== null && trim((string)$version) !== (string)$api->version) {
            throw new ApiException($api->t('This site serves version {version} of this API.', ['version' => $api->version]), 'unsupported_api_version', 400);
        }
    }

    /**
     * Whether the request's `If-None-Match` names this ETag. The comparison is weak, as the standard
     * says it must be for `If-None-Match`, because a server compressing the response, such as nginx
     * with gzip, sends it on as `W/"…"`, and the browser asks with that.
     */
    protected function matchesEtag(string $etag): bool
    {
        $header = trim((string)$this->request->getHeaders()->get('If-None-Match'));

        if ($header === '') {
            return false;
        }

        if ($header === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }

            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Release the session's lock without reading it. A console request, such as a test calling an
     * action directly, has no session.
     */
    protected function closeSession(): void
    {
        if (!Craft::$app->has('session')) {
            return;
        }

        $session = Craft::$app->getSession();

        if ($session->getIsActive()) {
            $session->close();
        }
    }

    /**
     * PHP sends these itself when a session starts, outside Craft's response, so they're taken back
     * here. There are none to take back from the command line.
     */
    protected function removeSessionHeaders(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }

        header_remove('Set-Cookie');
        header_remove('Expires');
        header_remove('Pragma');
        header_remove('Cache-Control');
    }
}
