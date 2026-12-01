<?php

namespace Drupal\Tests\triplestore_indexer\Traits;

use Drupal\triplestore_indexer_http_test\ScriptedResponseMiddleware;

/**
 * Shared helpers: module settings, scripted HTTP responses, queued jobs.
 */
trait TriplestoreIndexerTestTrait {

  /**
   * Saves the module settings the way the settings form does.
   *
   * @param array $overrides
   *   Values that replace the defaults below.
   */
  protected function configureIndexer(array $overrides = []): void {
    $values = $overrides + [
      'server_url' => 'http://triplestore.test/blazegraph',
      'namespace' => 'kb',
      'method_of_auth' => '-1',
      'aqj_max_retries' => 5,
      'aqj_retry_delay' => 100,
      'advancedqueue_id' => 'default',
    ];
    $config = \Drupal::configFactory()->getEditable('triplestore_indexer.settings');
    foreach ($values as $key => $value) {
      $config->set($key, $value);
    }
    $config->save();
  }

  /**
   * Scripts the responses of outgoing HTTP requests and clears the log.
   *
   * @param array $responses
   *   Responses keyed by a substring of the request URI, see
   *   \Drupal\triplestore_indexer_http_test\ScriptedResponseMiddleware.
   */
  protected function scriptResponses(array $responses): void {
    \Drupal::state()->set(ScriptedResponseMiddleware::RESPONSES, $responses);
    \Drupal::state()->set(ScriptedResponseMiddleware::REQUESTS, []);
  }

  /**
   * Returns the HTTP requests the scripted responses answered.
   *
   * @return array
   *   Each with keys method, uri, auth and authorization.
   */
  protected function getScriptedRequests(): array {
    \Drupal::state()->resetCache();
    return \Drupal::state()->get(ScriptedResponseMiddleware::REQUESTS, []);
  }

  /**
   * Builds a JSON-LD document whose graph holds the given @ids.
   *
   * @param string[] $ids
   *   The @id of each graph component, the described entity first.
   * @param array $first
   *   Extra properties of the first component.
   *
   * @return string
   *   The JSON-LD document.
   */
  protected function jsonld(array $ids, array $first = []): string {
    $graph = [];
    foreach ($ids as $i => $id) {
      $graph[] = ['@id' => $id] + ($i === 0 ? $first : []);
    }
    return json_encode(['@graph' => $graph]);
  }

  /**
   * Returns the jobs in a queue, oldest first.
   *
   * @param string $queue_id
   *   The queue ID.
   *
   * @return array
   *   Each with keys type, state and payload (decoded).
   */
  protected function queuedJobs(string $queue_id = 'default'): array {
    $rows = \Drupal::database()->select('advancedqueue', 'a')
      ->fields('a', ['type', 'state', 'payload'])
      ->condition('queue_id', $queue_id)
      ->orderBy('job_id')
      ->execute()
      ->fetchAll();
    $jobs = [];
    foreach ($rows as $row) {
      $jobs[] = [
        'type' => $row->type,
        'state' => $row->state,
        'payload' => json_decode($row->payload, TRUE),
      ];
    }
    return $jobs;
  }

  /**
   * Removes all jobs from the queues.
   */
  protected function clearJobs(): void {
    \Drupal::database()->delete('advancedqueue')->execute();
  }

}
