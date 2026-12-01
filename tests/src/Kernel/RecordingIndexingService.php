<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\triplestore_indexer\IndexingService;

/**
 * Indexing service whose triplestore requests return scripted responses.
 *
 * Only post() and delete(), the two methods that talk to the triplestore
 * with cURL, are replaced; serialization() and put() run unchanged. The
 * JSON-LD built for an entity can be scripted too.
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
   * The JSON-LD getJsonld() returns; NULL to build it.
   *
   * @var string|null
   */
  public $jsonld;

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

  /**
   * {@inheritdoc}
   */
  public function getJsonld(EntityInterface $entity) {
    $this->calls[] = ['jsonld', $entity->getEntityTypeId() . ':' . $entity->id()];
    return $this->jsonld ?? parent::getJsonld($entity);
  }

}
