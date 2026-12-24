<?php

namespace Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Message\RequestInterface;

/**
 * A Guzzle transport for the upgrade pins that answers every request it is
 * given, so a sync or backfill that makes as many requests as its windows
 * need never reaches the network and never runs out of scripted answers
 * (ScriptedGoogleTransport answers a fixed queue). Each request is answered
 * by the current answer function, or, by default, with an empty page for
 * data reads, a token for the token endpoint and 200 for anything else.
 * Every request is recorded.
 *
 * Bound as the container's Guzzle client, the same way
 * ScriptedGoogleTransport binds itself, so the OAuth flow and the Google
 * service resolve it.
 */
final class AnsweringGoogleTransport
{
    /** @var list<RequestInterface> */
    private array $seen = [];

    /** @var callable(RequestInterface): Response */
    private $answer;

    public static function bind(Container $app): self
    {
        $transport = new self();
        $stack = HandlerStack::create(function (RequestInterface $request, array $options) use ($transport) {
            $transport->seen[] = $request;

            return (new MockHandler([($transport->answer)($request)]))($request, $options);
        });
        $client = new Client(['handler' => $stack]);
        $app->instance(Client::class, $client);
        $app->instance('guzzle', $client);

        return $transport;
    }

    private function __construct()
    {
        $this->answer = self::defaultAnswer(...);
    }

    /** Answer the following requests with $answer; null restores the default. */
    public function answerWith(?callable $answer): void
    {
        $this->answer = $answer ?? self::defaultAnswer(...);
    }

    public static function defaultAnswer(RequestInterface $request): Response
    {
        $uri = (string) $request->getUri();
        if (str_starts_with($uri, 'https://oauth2.googleapis.com/token')) {
            return self::json(200, [
                'access_token' => 'upgrade-access-token',
                'refresh_token' => 'upgrade-refresh-token',
                'expires_in' => 3600,
                'scope' => implode(' ', array_map(
                    fn ($bundle) => $bundle->scopeString(),
                    \ClarionApp\LifeLogBackend\Google\Oauth\ScopeBundle::all(),
                )),
            ]);
        }
        if (str_contains($uri, ':readList') || str_contains($uri, ':rollUp')) {
            return self::json(200, ['nextPageToken' => null]);
        }

        return new Response(200);
    }

    public static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    /**
     * The requests since the last call, as method, URI and Authorization
     * header, and forget them.
     *
     * @return list<array{method: string, uri: string, authorization: string}>
     */
    public function take(): array
    {
        $taken = array_map(fn (RequestInterface $request) => [
            'method' => $request->getMethod(),
            'uri' => (string) $request->getUri(),
            'authorization' => $request->getHeaderLine('Authorization'),
        ], $this->seen);
        $this->seen = [];

        return $taken;
    }
}
