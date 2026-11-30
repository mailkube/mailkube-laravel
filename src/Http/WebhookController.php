<?php

declare(strict_types=1);

namespace Mailkube\Laravel\Http;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Mailkube\Exception\SignatureVerificationException;
use Mailkube\Laravel\Config;
use Mailkube\Laravel\Events\WebhookReceived;
use Mailkube\Webhooks;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Answers mailkube's registration handshake, then receives each delivery, verifies it, and hands
 * it to the application as a Laravel event.
 *
 * There is no cryptography in this class. Verification is the SDK's, and deliberately so: a
 * signature check reimplemented per framework is a signature check that disagrees per framework.
 * What belongs here is the part that is genuinely Laravel's: getting the raw bytes out of a
 * {@see Request}, and dispatching through the framework's own event bus.
 */
final class WebhookController
{
    /**
     * The `hub.mode` mailkube's registration probe carries.
     */
    private const HANDSHAKE_MODE = 'subscribe';

    /**
     * The longest `hub.challenge` the handshake echoes, in characters. mailkube sends 32.
     */
    private const MAX_CHALLENGE_LENGTH = 256;

    /**
     * Answer mailkube's registration handshake, the GET on the delivery route.
     *
     * mailkube keeps an endpoint URL only after `GET <url>?hub.mode=subscribe&hub.challenge=<token>`
     * answers 200 with the token as the body. No secret is read here: mailkube shows the signing
     * secret only once registration has succeeded, so the probe reaches an endpoint that has none.
     */
    public function handshake(Request $request): Response
    {
        // PHP folds the dot of a parameter name into an underscore when it fills `$_GET`, and
        // Laravel reads a dot in a key as nesting. Symfony's parser reads the raw query string and
        // keeps each name as sent, so `hub.mode` is matched exactly, as every integration matches it.
        $query = HeaderUtils::parseQuery($request->getQueryString() ?? '');
        $challenge = $query['hub.challenge'] ?? null;

        if (($query['hub.mode'] ?? null) !== self::HANDSHAKE_MODE || ! self::isChallenge($challenge)) {
            return new Response('bad handshake', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain']);
        }

        return new Response($challenge, Response::HTTP_OK, ['Content-Type' => 'text/plain']);
    }

    /**
     * Handle one delivery.
     */
    public function __invoke(Request $request, ConfigRepository $config, Dispatcher $events): JsonResponse
    {
        $secret = Config::webhookSecret($config);

        if ($secret === null) {
            // The route exists, so the application asked for it, but nothing can be verified. A 500
            // is right: this is the receiver misconfigured, not the sender misbehaving, and a 4xx
            // would tell the platform to stop retrying a delivery that is perfectly good.
            return new JsonResponse(
                ['message' => 'No webhook signing secret is configured.'],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        try {
            $event = Webhooks::verify(
                // getContent() is the body EXACTLY as received. The signature covers those bytes,
                // so anything that decodes and re-encodes first (a JSON round trip, a middleware
                // that rewrites the input) changes what gets verified and every delivery fails.
                $request->getContent(),
                self::headers($request),
                $secret,
                ...self::tolerance($config),
            );
        } catch (SignatureVerificationException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $events->dispatch(new WebhookReceived($event));

        // Acknowledge immediately. Listeners run in this request unless the application queues
        // them, so slow work here becomes delivery latency and eventually a retry storm.
        return new JsonResponse(['message' => 'ok']);
    }

    /**
     * Tell whether a `hub.challenge` value is one the handshake echoes: a string of 1 to 256 characters.
     *
     * Characters, not bytes, which is how mailkube-django counts them. A repeated `hub.challenge[]`
     * arrives as a list and is refused.
     *
     * @phpstan-assert-if-true string $challenge
     */
    private static function isChallenge(mixed $challenge): bool
    {
        if (! is_string($challenge)) {
            return false;
        }

        $length = mb_strlen($challenge, 'UTF-8');

        return $length > 0 && $length <= self::MAX_CHALLENGE_LENGTH;
    }

    /**
     * Flatten Symfony's header bag into the single-value map the SDK reads.
     *
     * HTTP allows a header to repeat, so the bag stores every name as a list. The signature headers
     * never repeat, and `get()` returns the first value, the one that was sent. The names come from
     * `keys()` rather than from `all()`'s keys: PHP turns a numeric header name into an integer key,
     * which symfony/http-foundation 8.2 declares and `keys()` converts back to a string.
     *
     * @phpstan-return array<string, string>
     */
    private static function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->keys() as $name) {
            $first = $request->headers->get($name);
            if ($first !== null) {
                $headers[$name] = $first;
            }
        }

        return $headers;
    }

    /**
     * Spread the freshness tolerance only when configured, so the SDK's default survives.
     *
     * @phpstan-return array<string, int>
     */
    private static function tolerance(ConfigRepository $config): array
    {
        $tolerance = Config::webhookTolerance($config);

        return $tolerance === null ? [] : ['toleranceSeconds' => $tolerance];
    }
}
