<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the components queued with delete jobs, and that deletes never fail.
 *
 * Deleting a node or term queues a delete job that also names the other
 * components of its JSON-LD (author, terms; a term's owl:sameAs links). That
 * JSON-LD is built inside Drupal, so it needs no request to the site and no
 * credentials, and works for unpublished content. When it can't be built,
 * the job is queued without the components and a warning is logged; the
 * delete itself always goes ahead. These are the API deletes that Drush,
 * bulk operations and other modules use.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class DeleteComponentsTest extends TriplestoreIndexerKernelTestBase {

  use EntityReferenceFieldCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['link', 'dblog'];

  /**
   * The owl:sameAs predicate.
   */
  const SAME_AS = 'http://www.w3.org/2002/07/owl#sameAs';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
    // The JSON-LD URIs are built from the request, as $base_url is on sites.
    $GLOBALS['base_url'] = \Drupal::request()->getSchemeAndHttpHost();

    // Articles reference tags; tags link to authorities.
    $this->createEntityReferenceField('node', 'article', 'field_tags', 'Tags', 'taxonomy_term');
    FieldStorageConfig::create([
      'field_name' => 'field_authority',
      'entity_type' => 'taxonomy_term',
      'type' => 'link',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_authority',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'tags',
    ])->save();

    $this->mapArticleAuthor();
    rdf_get_mapping('node', 'article')
      ->setFieldMapping('field_tags', [
        'properties' => ['schema:about'],
        'mapping_type' => 'rel',
      ])
      ->save();
    rdf_get_mapping('taxonomy_term', 'tags')
      ->setFieldMapping('field_authority', ['properties' => ['owl:sameAs']])
      ->save();
    $this->config('jsonld.settings')->set('rdf_namespaces', [
      ['prefix' => 'owl', 'namespace' => 'http://www.w3.org/2002/07/owl#'],
    ])->save();
  }

  /**
   * Returns the JSON-LD URI of an entity.
   */
  protected function uri(string $type, $id): string {
    return $GLOBALS['base_url'] . "/$type/$id?_format=jsonld";
  }

  /**
   * Creates an article that references a term.
   */
  protected function createTaggedArticle(bool $published, $tid): NodeInterface {
    return $this->createNode([
      'status' => $published,
      'field_tags' => [['target_id' => $tid]],
    ]);
  }

  /**
   * Asserts the one queued job and clears the queue.
   *
   * @param string $type
   *   The entity type of the job.
   * @param int|string $id
   *   The entity ID of the job.
   * @param string[]|null $others
   *   The expected other components, NULL when there should be none.
   */
  protected function assertDeleteJob(string $type, $id, ?array $others): void {
    $jobs = $this->queuedJobs();
    $this->assertCount(1, $jobs);
    $expected = [
      'nid' => $id,
      'type' => $type,
      'action' => 'delete',
      'max_tries' => 5,
      'retry_delay' => 100,
    ];
    if ($others !== NULL) {
      $expected['others'] = $others;
    }
    $this->assertEquals($expected, $jobs[0]['payload']);
    $this->clearJobs();
  }

  /**
   * Published and unpublished nodes get their components, with any auth.
   *
   * The site's JSON-LD route is forbidden and no password is stored, as on
   * sites where nobody filled in the Basic Authentication password.
   */
  public function testNodeComponentsWithoutRequest(): void {
    $term = $this->createTerm();
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);

    foreach ([
      ['method_of_auth' => '-1'],
      ['method_of_auth' => 'digest', 'admin_username' => 'indexer', 'admin_password' => NULL],
      ['method_of_auth' => 'jwt', 'jwt_token' => 'abc.def', 'admin_password' => NULL],
    ] as $settings) {
      $this->configureIndexer($settings);
      foreach ([TRUE, FALSE] as $published) {
        $node = $this->createTaggedArticle($published, $term->id());
        $this->clearJobs();

        $node->delete();

        $this->assertDeleteJob('node', $node->id(), [
          $this->uri('user', $node->getOwnerId()),
          $this->uri('taxonomy/term', $term->id()),
        ]);
      }
    }
    $this->assertSame([], $this->getScriptedRequests());
    $this->assertSame([], $this->loggedWarnings());
  }

  /**
   * A term gets its owl:sameAs links without a request.
   */
  public function testTermSameAsWithoutRequest(): void {
    $this->configureIndexer(['method_of_auth' => 'jwt', 'jwt_token' => 'abc']);
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);
    $term = $this->createTerm([
      'status' => FALSE,
      'field_authority' => [
        ['uri' => 'http://id.loc.gov/authorities/subjects/sh1'],
        ['uri' => 'http://vocab.getty.edu/aat/2'],
      ],
    ]);
    $this->clearJobs();

    $term->delete();

    $this->assertDeleteJob('taxonomy_term', $term->id(), [
      'http://id.loc.gov/authorities/subjects/sh1',
      'http://vocab.getty.edu/aat/2',
    ]);
    $this->assertSame([], $this->getScriptedRequests());
  }

  /**
   * Bulk deletes go through while the site can't be reached.
   */
  public function testBulkDeleteWithUnreachableSite(): void {
    $this->configureIndexer();
    $this->scriptResponses([
      '_format=jsonld' => ['errno' => 7, 'message' => 'cURL error 7: Failed to connect'],
    ]);
    $terms = [$this->createTerm(), $this->createTerm()];
    $nodes = [
      $this->createTaggedArticle(TRUE, $terms[0]->id()),
      $this->createTaggedArticle(FALSE, $terms[1]->id()),
    ];
    $this->clearJobs();
    $node_storage = $this->container->get('entity_type.manager')->getStorage('node');
    $term_storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');

    $node_storage->delete($nodes);
    $term_storage->delete($terms);

    $node_storage->resetCache();
    $term_storage->resetCache();
    $this->assertSame([], $node_storage->loadMultiple());
    $this->assertSame([], $term_storage->loadMultiple());
    $jobs = $this->queuedJobs();
    $this->assertSame(
      [
        ['node', $nodes[0]->id()],
        ['node', $nodes[1]->id()],
        ['taxonomy_term', $terms[0]->id()],
        ['taxonomy_term', $terms[1]->id()],
      ],
      array_map(fn($job) => [$job['payload']['type'], $job['payload']['nid']], $jobs)
    );
    $this->assertEquals(
      [$this->uri('user', $nodes[1]->getOwnerId()), $this->uri('taxonomy/term', $terms[1]->id())],
      $jobs[1]['payload']['others']
    );
  }

  /**
   * When the JSON-LD can't be built, the job is queued without components.
   */
  public function testJsonldNotBuilt(): void {
    $this->configureIndexer();
    $this->scriptResponses([
      '_format=jsonld' => ['errno' => 7, 'message' => 'cURL error 7: Failed to connect'],
    ]);
    $term = $this->createTerm([
      'field_authority' => [['uri' => 'http://id.loc.gov/authorities/subjects/sh1']],
    ]);
    $node = $this->createTaggedArticle(FALSE, $term->id());
    $this->clearJobs();
    $this->breakJsonld('Normalizer failed');

    $node->delete();
    $this->assertDeleteJob('node', $node->id(), NULL);
    $term->delete();
    $this->assertDeleteJob('taxonomy_term', $term->id(), NULL);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertNull($storage->load($node->id()));
    $this->assertSame([
      'The triplestore delete job for node ' . $node->id() . ' was queued without the other components of its JSON-LD (Normalizer failed).',
      'The triplestore delete job for taxonomy_term ' . $term->id() . ' was queued without the other components of its JSON-LD (Normalizer failed).',
    ], $this->loggedWarnings());
  }

}
