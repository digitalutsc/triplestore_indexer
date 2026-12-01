<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\triplestore_indexer\IndexingService;

/**
 * Indexing service whose triplestore requests return scripted responses.
 *
 * Only post() and delete(), the two methods that talk to the triplestore
 * with cURL, are replaced; serialization() and put() run unchanged.
 */
class RecordingIndexingService extends IndexingService {

  /**
   * The triplestore requests made, each [method, argument].
   *
   * @var array
   */
  public $calls = [];

  /**
   * The responses to return, in order; FALSE once they run out.
   *
   * @var array
   */
  public $responses = [];

  /**
   * {@inheritdoc}
   */
  public function post(string $data) {
    $this->calls[] = ['post', $data];
    return array_shift($this->responses) ?? FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $uri) {
    $this->calls[] = ['delete', $uri];
    return array_shift($this->responses) ?? FALSE;
  }

}
