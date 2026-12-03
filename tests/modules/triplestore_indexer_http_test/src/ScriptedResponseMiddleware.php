<?php

namespace Drupal\triplestore_indexer_http_test;

use Drupal\Core\State\StateInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Answers outgoing HTTP requests from the responses scripted in state.
 *
 * State key "triplestore_indexer_http_test.responses" maps a substring of
 * the request URI to a response: ['status' => 200, 'body' => '...'], or
 * ['errno' => 7, 'message' => '...'] for a connection error. The first
 * matching entry wins; a request that matches none goes out unchanged.
 * Every matched request is logged in "triplestore_indexer_http_test.requests"
 * with its method, URI, Guzzle "auth" option and Authorization header.
 */
class ScriptedResponseMiddleware {

  /**
   * State key holding the scripted responses.
   */
  const RESPONSES = 'triplestore_indexer_http_test.responses';

  /**
   * State key holding the log of answered requests.
   */
  const REQUESTS = 'triplestore_indexer_http_test.requests';

  /**
   * The state service.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * Constructs the middleware.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(StateInterface $state) {
    $this->state = $state;
  }

  /**
   * Returns the Guzzle middleware.
   */
  public function __invoke() {
    return function (callable $handler) {
      return function (RequestInterface $request, array $options) use ($handler) {
        $uri = (string) $request->getUri();
        $this->state->resetCache();
        foreach ($this->state->get(self::RESPONSES, []) as $needle => $response) {
          if (!str_contains($uri, $needle)) {
            continue;
          }
          $log = $this->state->get(self::REQUESTS, []);
          $log[] = [
            'method' => $request->getMethod(),
            'uri' => $uri,
            'auth' => $options['auth'] ?? NULL,
            'authorization' => $request->getHeaderLine('Authorization'),
          ];
          $this->state->set(self::REQUESTS, $log);
          if (isset($response['errno'])) {
            return Create::rejectionFor(new ConnectException(
              $response['message'] ?? 'cURL error ' . $response['errno'],
              $request,
              NULL,
              ['errno' => $response['errno']]
            ));
          }
          return Create::promiseFor(new Response(
            $response['status'] ?? 200,
            $response['headers'] ?? [],
            $response['body'] ?? ''
          ));
        }
        return $handler($request, $options);
      };
    };
  }

}
