<?php

namespace Drupal\Tests\triplestore_indexer\Functional;

use Drupal\node\Entity\NodeType;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\triplestore_indexer\Traits\TriplestoreIndexerTestTrait;

/**
 * Base class: the module, scripted HTTP responses and a content type.
 *
 * The test site's own HTTP requests (the triplestore server check and the
 * JSON-LD lookups) are answered by triplestore_indexer_http_test, so no
 * request reaches a real triplestore or the single-threaded test server.
 */
abstract class TriplestoreIndexerBrowserTestBase extends BrowserTestBase {

  use TriplestoreIndexerTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'triplestore_indexer',
    'triplestore_indexer_http_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // No body field: see the testing profile's node.body storage.
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

}
