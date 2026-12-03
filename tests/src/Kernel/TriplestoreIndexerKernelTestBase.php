<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\triplestore_indexer\Traits\TriplestoreIndexerTestTrait;

/**
 * Base class: the module with its contexts, actions and a content model.
 */
abstract class TriplestoreIndexerKernelTestBase extends EntityKernelTestBase {

  use MediaTypeCreationTrait;
  use TriplestoreIndexerTestTrait;

  /**
   * The base URL the module builds JSON-LD URIs from.
   */
  const BASE_URL = 'http://site.test';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file',
    'image',
    'media',
    'media_test_source',
    'node',
    'taxonomy',
    'serialization',
    'hal',
    'rdf',
    'jsonld',
    'rest',
    'advancedqueue',
    'context',
    'triplestore_indexer',
    'triplestore_indexer_http_test',
  ];

  /**
   * The media type used by the tests.
   *
   * @var \Drupal\media\MediaTypeInterface
   */
  protected $mediaType;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('advancedqueue', ['advancedqueue']);
    $this->installConfig([
      'system',
      'field',
      'file',
      'image',
      'media',
      'node',
      'taxonomy',
      'advancedqueue',
      'jsonld',
      'triplestore_indexer',
    ]);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->mediaType = $this->createMediaType('test');

    $GLOBALS['base_url'] = self::BASE_URL;
    $this->setCurrentUser($this->createUser([], NULL, TRUE));
  }

  /**
   * Creates a node.
   */
  protected function createNode(array $values = []): Node {
    $node = Node::create($values + ['type' => 'article', 'title' => 'Item']);
    $node->save();
    return $node;
  }

  /**
   * Creates a taxonomy term.
   */
  protected function createTerm(array $values = []): Term {
    $term = Term::create($values + ['vid' => 'tags', 'name' => 'Tag']);
    $term->save();
    return $term;
  }

  /**
   * Creates a media item.
   */
  protected function createMedia(array $values = []): Media {
    $media = Media::create($values + [
      'bundle' => $this->mediaType->id(),
      'name' => 'Media',
      'field_media_test' => 'value',
    ]);
    $media->save();
    return $media;
  }

}
