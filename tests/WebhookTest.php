<?php

declare(strict_types=1);

namespace Mailkube\Laravel\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Mailkube\Laravel\Events\WebhookReceived;
use Mailkube\Laravel\Tests\Support\EnforcedCsrf;
use Mailkube\Webhooks;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\DefineRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The inbound webhook endpoint: the registration handshake, verification, dispatch, and the ways it
 * refuses.
 */
final class WebhookTest extends TestCase
{
    private const PATH = 'webhooks/mailkube';

    private const SECRET = 'whsec_test';

    /**
     * Every class name the `web` group lists for CSRF on a supported Laravel major.
     *
     * Laravel 12 names `ValidateCsrfToken`, Laravel 13 names `PreventRequestForgery`, and older
     * application skeletons name a subclass of `VerifyCsrfToken`. Strings rather than `::class`,
     * because each one is absent on some major.
     */
    private const CSRF_MIDDLEWARE = [
        'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken',
        'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
        VerifyCsrfToken::class,
    ];

    /**
     * Turn the endpoint on for this test class.
     *
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $config->set('mailkube.webhooks.path', self::PATH);
        $config->set('mailkube.webhooks.secret', self::SECRET);

        // The `web` group encrypts cookies, which needs a key. A fixed test value, never a secret.
        $config->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    #[Test]
    public function aValidDeliveryIsAcknowledgedAndDispatched(): void
    {
        Event::fake([WebhookReceived::class]);

        $body = $this->body();

        $this->call('POST', self::PATH, [], [], [], $this->signedHeaders($body), $body)
            ->assertOk();

        Event::assertDispatched(WebhookReceived::class);
    }

    #[Test]
    public function theDispatchedEventCarriesTheTypedSdkEvent(): void
    {
        $received = null;
        Event::listen(WebhookReceived::class, function (WebhookReceived $event) use (&$received): void {
            $received = $event;
        });

        $body = $this->body();
        $this->call('POST', self::PATH, [], [], [], $this->signedHeaders($body), $body)->assertOk();

        self::assertInstanceOf(WebhookReceived::class, $received);
        self::assertSame('email.delivered', $received->event->type);
    }

    #[Test]
    public function aTamperedBodyIsRejected(): void
    {
        $body = $this->body();
        $headers = $this->signedHeaders($body);

        // Signed one body, delivered another: the exact shape of a forged or corrupted delivery.
        $this->call('POST', self::PATH, [], [], [], $headers, $this->body(emailId: 'em_tampered'))
            ->assertStatus(400);
    }

    #[Test]
    public function aDeliveryWithNoSignatureIsRejected(): void
    {
        $this->call('POST', self::PATH, [], [], [], [], $this->body())->assertStatus(400);
    }

    #[Test]
    public function anUnconfiguredSecretIsAServerErrorNotAClientError(): void
    {
        $this->config()->set('mailkube.webhooks.secret', null);

        $body = $this->body();

        // 500, not 4xx. The route exists because the application asked for it, so this is the
        // receiver misconfigured, and a 4xx would tell the platform to stop retrying a delivery
        // that was perfectly good.
        $this->call('POST', self::PATH, [], [], [], $this->signedHeaders($body), $body)
            ->assertStatus(500);
    }

    #[Test]
    public function verificationRunsAgainstTheRawBytes(): void
    {
        // Signed over bytes whose JSON re-encoding would differ: extra whitespace and a non-ASCII
        // character. If anything in the request path decoded and re-encoded the body before
        // verification, the signature would no longer match and this would fail.
        $body = '{"type": "email.delivered",  "data": {"email_id": "em_é"}}';

        $this->call('POST', self::PATH, [], [], [], $this->signedHeaders($body), $body)
            ->assertOk();
    }

    #[Test]
    public function theRouteIsRegisteredUnderAPredictableName(): void
    {
        // The counterpart lives in ProviderTest, where the endpoint is left at its default: a route
        // assertion has to be made in an application booted with the configuration under test,
        // because the provider registers routes once, at boot.
        self::assertNotNull(
            $this->container()->make('router')->getRoutes()->getByName('mailkube.webhooks'),
        );
    }

    #[Test]
    public function theHandshakeIsAnsweredBeforeAnySecretIsConfigured(): void
    {
        // mailkube shows the signing secret only once registration has succeeded, so the probe
        // arrives at an endpoint that cannot verify anything yet and must still be answered.
        $this->config()->set('mailkube.webhooks.secret', null);

        $response = $this->get(self::PATH . '?hub.mode=subscribe&hub.challenge=a1b2c3');

        $response->assertOk();
        self::assertSame('a1b2c3', $response->getContent());
    }

    #[Test]
    public function theHandshakeAnswersInPlainText(): void
    {
        $response = $this->get(self::PATH . '?hub.mode=subscribe&hub.challenge=a1b2c3');

        self::assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
    }

    #[Test]
    public function aChallengeOfExactly256CharactersIsEchoed(): void
    {
        $challenge = str_repeat('x', 256);

        $response = $this->get(self::PATH . '?hub.mode=subscribe&hub.challenge=' . $challenge);

        $response->assertOk();
        self::assertSame($challenge, $response->getContent());
    }

    #[Test]
    public function theChallengeLengthCountsCharactersNotBytes(): void
    {
        // 256 characters, 512 bytes. The limit is the one mailkube-django applies, which counts
        // characters, so a byte count here would refuse what every other integration accepts.
        $challenge = str_repeat('é', 256);

        $response = $this->get(self::PATH . '?hub.mode=subscribe&hub.challenge=' . rawurlencode($challenge));

        $response->assertOk();
        self::assertSame($challenge, $response->getContent());
    }

    /**
     * Query strings the handshake must refuse.
     *
     * @return array<string, array{string}>
     */
    public static function malformedHandshakes(): array
    {
        return [
            'no parameters' => [''],
            'another mode' => ['hub.mode=unsubscribe&hub.challenge=a1b2c3'],
            'no challenge' => ['hub.mode=subscribe'],
            'an empty challenge' => ['hub.mode=subscribe&hub.challenge='],
            'a challenge of 257 characters' => ['hub.mode=subscribe&hub.challenge=' . str_repeat('x', 257)],
            'a challenge sent as a list' => ['hub.mode=subscribe&hub.challenge[]=a1b2c3'],
            // PHP folds the dot of a parameter name into an underscore when it fills `$_GET`. The
            // handshake reads the names as sent, so the folded spelling is a different parameter.
            'the folded parameter names' => ['hub_mode=subscribe&hub_challenge=a1b2c3'],
        ];
    }

    #[Test]
    #[DataProvider('malformedHandshakes')]
    public function anythingButAWellFormedHandshakeIsRefused(string $query): void
    {
        $response = $this->get(self::PATH . '?' . $query);

        $response->assertStatus(400);
        self::assertSame('bad handshake', $response->getContent());
    }

    #[Test]
    #[DefineEnvironment('enforceCsrfOnTheWebGroup')]
    public function aDeliveryIsAcceptedWithCsrfEnforcedOnItsMiddlewareGroup(): void
    {
        $body = $this->body();

        // No session, no token: exactly what a mailkube delivery carries.
        $this->call('POST', self::PATH, [], [], [], $this->signedHeaders($body), $body)
            ->assertOk();
    }

    #[Test]
    #[DefineEnvironment('enforceCsrfOnTheWebGroup')]
    #[DefineRoute('defineAnUnexemptedWebRoute')]
    public function theEnforcedCsrfCheckRefusesAnUnexemptedRoute(): void
    {
        // The control for the test above. Without it, a harness that still skipped CSRF would let
        // that test pass for the wrong reason.
        $this->call('POST', 'csrf-control', [], [], [], [], '{}')->assertStatus(419);
    }

    #[Test]
    #[DefineEnvironment('enforceCsrfOnTheWebGroup')]
    public function theHandshakeIsAnsweredInTheWebGroup(): void
    {
        $this->get(self::PATH . '?hub.mode=subscribe&hub.challenge=a1b2c3')->assertOk();
    }

    #[Test]
    public function bothRoutesSurviveRouteCaching(): void
    {
        // `php artisan route:cache` compiles the collection and refuses two routes sharing a name.
        // Compiling here proves the handshake route and the delivery route can be cached together.
        $this->compileRoutes();
    }

    #[Test]
    #[DefineRoute('defineTheDocumentedProbeRoute')]
    public function anApplicationsOwnProbeRouteOnTheSamePathStillWins(): void
    {
        // Applications that followed the earlier documentation registered their own GET route on
        // this path. Laravel loads application routes after package providers boot, and a later
        // route for the same method and URI replaces the earlier one, so theirs keeps answering.
        $this->get(self::PATH . '?hub.mode=subscribe&hub.challenge=a1b2c3')
            ->assertOk()
            ->assertContent('application:a1b2c3');

        $body = $this->body();
        $this->call('POST', self::PATH, [], [], [], $this->signedHeaders($body), $body)->assertOk();

        $this->compileRoutes();
    }

    /**
     * Compile the route collection the way `php artisan route:cache` does, which throws when two
     * routes share a name.
     */
    private function compileRoutes(): void
    {
        $routes = $this->container()->make('router')->getRoutes();
        self::assertInstanceOf(RouteCollection::class, $routes);

        $routes->compile();
    }

    /**
     * Put the endpoint in the `web` group and make that group's CSRF check real.
     *
     * @param Application $app
     */
    protected function enforceCsrfOnTheWebGroup($app): void
    {
        $app->make('config')->set('mailkube.webhooks.middleware', ['web']);

        foreach (self::CSRF_MIDDLEWARE as $class) {
            $app->bind($class, EnforcedCsrf::class);
        }
    }

    /**
     * A POST route in the `web` group that nothing exempts from CSRF.
     */
    protected function defineAnUnexemptedWebRoute(Router $router): void
    {
        $router->post('csrf-control', static fn (): string => 'ok')->middleware('web');
    }

    /**
     * The probe route the earlier documentation told applications to add, in `routes/web.php`.
     *
     * It prefixes its answer so the test can tell which route replied.
     */
    protected function defineTheDocumentedProbeRoute(Router $router): void
    {
        $router->middleware('web')->group(static function (Router $router): void {
            $router->get(self::PATH, static function (Request $request): string {
                $challenge = $request->query('hub_challenge');

                return 'application:' . (is_string($challenge) ? $challenge : '');
            });
        });
    }

    /**
     * Build a webhook body.
     */
    private function body(string $emailId = 'em_1'): string
    {
        return json_encode([
            'type' => 'email.delivered',
            'data' => ['email_id' => $emailId, 'delivery' => ['recipient' => 'customer@example.test']],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Sign a body with the SDK's own signer, in the header shape the framework hands to PHP.
     *
     * Using `Webhooks::sign()` rather than an HMAC written here is deliberate: a fixture built from
     * a second implementation only proves this test agrees with itself, and would keep passing if
     * the SDK changed the signing scheme.
     *
     * @return array<string, string>
     */
    private function signedHeaders(string $body, string $id = 'wh_1'): array
    {
        $timestamp = gmdate('c');

        return [
            'HTTP_X_WEBHOOK_ID' => $id,
            'HTTP_X_WEBHOOK_TS' => $timestamp,
            'HTTP_X_WEBHOOK_SIG' => Webhooks::sign($id, $timestamp, $body, self::SECRET),
        ];
    }
}
