<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\context\Entity\Context;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the jobs queued when content, terms and media change.
 *
 * The entity hooks run the module's context reactions, whose actions call
 * queue_process().
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class JobCreationTest extends TriplestoreIndexerKernelTestBase {

  /**
   * Without a configured queue nothing is queued or requested.
   */
  public function testNothingQueuedWhenNotConfigured(): void {
    $this->scriptResponses(['_format=jsonld' => ['body' => $this->jsonld([])]]);

    $node = $this->createNode();
    $node->setTitle('Changed')->save();
    $term = $this->createTerm();
    $media = $this->createMedia();
    $node->delete();
    $term->delete();
    $media->delete();

    $this->assertSame([], $this->queuedJobs());
    $this->assertSame([], $this->getScriptedRequests());
  }

  /**
   * Saving content queues an index job with the configured retry settings.
   */
  public function testInsertAndUpdateQueueIndexJobs(): void {
    $this->configureIndexer(['aqj_max_retries' => 3, 'aqj_retry_delay' => 60]);

    $node = $this->createNode();
    $node->setTitle('Changed')->save();
    $term = $this->createTerm();
    $media = $this->createMedia();

    $expected = [];
    foreach ([
      [$node->id(), 'node'],
      [$node->id(), 'node'],
      [$term->id(), 'taxonomy_term'],
      [$media->id(), 'media'],
    ] as [$id, $type]) {
      $expected[] = [
        'type' => 'triplestore_index_job',
        'state' => 'queued',
        'payload' => [
          'nid' => $id,
          'type' => $type,
          'action' => 'insert',
          'max_tries' => 3,
          'retry_delay' => 60,
        ],
      ];
    }
    $this->assertEquals($expected, $this->queuedJobs());
  }

  /**
   * Jobs go to the queue named in the settings.
   */
  public function testJobsGoToConfiguredQueue(): void {
    $this->container->get('entity_type.manager')
      ->getStorage('advancedqueue_queue')
      ->create([
        'id' => 'triplestore',
        'label' => 'Triplestore',
        'backend' => 'database',
        'backend_configuration' => ['lease_time' => 300],
        'processor' => 'cron',
        'processing_time' => 90,
      ])->save();
    $this->configureIndexer(['advancedqueue_id' => 'triplestore']);

    $this->createNode();

    $this->assertSame([], $this->queuedJobs('default'));
    $this->assertCount(1, $this->queuedJobs('triplestore'));
  }

  /**
   * A queue that no longer exists doesn't stop content from being saved.
   */
  public function testMissingQueueDoesNotBreakSaving(): void {
    $this->configureIndexer(['advancedqueue_id' => 'deleted_queue']);

    $node = $this->createNode();
    $term = $this->createTerm();
    $media = $this->createMedia();

    $this->assertNotNull($node->id());
    $this->assertNotNull($term->id());
    $this->assertNotNull($media->id());
    $this->assertSame([], $this->queuedJobs());
  }

  /**
   * Deleting a node queues a delete job with its associated components.
   */
  public function testDeleteNodeQueuesComponents(): void {
    $term = $this->createTerm();
    $node = $this->createNode();
    $this->configureIndexer();
    $node_uri = self::BASE_URL . '/node/' . $node->id() . '?_format=jsonld';
    $user_uri = self::BASE_URL . '/user/1?_format=jsonld';
    $term_uri = self::BASE_URL . '/taxonomy/term/' . $term->id() . '?_format=jsonld';
    $this->scriptResponses([
      '/node/' . $node->id() . '?_format=jsonld' => [
        'body' => $this->jsonld([$node_uri, $user_uri, $term_uri]),
      ],
    ]);

    $node->delete();

    $jobs = $this->queuedJobs();
    $this->assertCount(1, $jobs);
    $this->assertEquals([
      'nid' => $node->id(),
      'type' => 'node',
      'action' => 'delete',
      'max_tries' => 5,
      'retry_delay' => 100,
      'others' => [$user_uri, $term_uri],
    ], $jobs[0]['payload']);
    $requests = $this->getScriptedRequests();
    $this->assertCount(1, $requests);
    $this->assertSame('GET', $requests[0]['method']);
    $this->assertSame($node_uri, $requests[0]['uri']);
  }

  /**
   * A node whose graph holds only itself is deleted without "others".
   */
  public function testDeleteNodeWithoutComponents(): void {
    $node = $this->createNode();
    $this->configureIndexer();
    $this->scriptResponses([
      '_format=jsonld' => ['body' => $this->jsonld(['node'])],
    ]);

    $node->delete();

    $jobs = $this->queuedJobs();
    $this->assertCount(1, $jobs);
    $this->assertSame('delete', $jobs[0]['payload']['action']);
    $this->assertArrayNotHasKey('others', $jobs[0]['payload']);
  }

  /**
   * Deleting a term queues a delete job with its owl:sameAs references.
   */
  public function testDeleteTermQueuesSameAs(): void {
    $term = $this->createTerm();
    $this->configureIndexer();

    // Without an owl namespace, the term's JSON-LD isn't fetched.
    $this->scriptResponses(['_format=jsonld' => ['body' => $this->jsonld([])]]);
    $this->createTerm()->delete();
    $this->assertSame([], $this->getScriptedRequests());
    $this->assertArrayNotHasKey('others', $this->queuedJobs()[0]['payload']);
    $this->clearJobs();

    $this->config('jsonld.settings')->set('rdf_namespaces', [
      ['prefix' => 'owl', 'namespace' => 'http://www.w3.org/2002/07/owl#'],
    ])->save();
    $term_uri = self::BASE_URL . '/taxonomy/term/' . $term->id() . '?_format=jsonld';
    $this->scriptResponses([
      '_format=jsonld' => [
        'body' => $this->jsonld([$term_uri], [
          'http://www.w3.org/2002/07/owl#sameAs' => [
            ['@id' => 'http://id.loc.gov/authorities/subjects/sh1'],
            ['@id' => 'http://vocab.getty.edu/aat/2'],
          ],
        ]),
      ],
    ]);

    $term->delete();

    $jobs = $this->queuedJobs();
    $this->assertCount(1, $jobs);
    $this->assertEquals([
      'nid' => $term->id(),
      'type' => 'taxonomy_term',
      'action' => 'delete',
      'max_tries' => 5,
      'retry_delay' => 100,
      'others' => [
        'http://id.loc.gov/authorities/subjects/sh1',
        'http://vocab.getty.edu/aat/2',
      ],
    ], $jobs[0]['payload']);
    $this->assertSame($term_uri, $this->getScriptedRequests()[0]['uri']);
  }

  /**
   * Deleting media queues a delete job without any request.
   */
  public function testDeleteMediaQueuesDeleteJob(): void {
    $media = $this->createMedia();
    $this->configureIndexer();
    $this->scriptResponses(['_format=jsonld' => ['body' => $this->jsonld([])]]);

    $media->delete();

    $this->assertEquals([
      [
        'type' => 'triplestore_index_job',
        'state' => 'queued',
        'payload' => [
          'nid' => $media->id(),
          'type' => 'media',
          'action' => 'delete',
          'max_tries' => 5,
          'retry_delay' => 100,
        ],
      ],
    ], $this->queuedJobs());
    $this->assertSame([], $this->getScriptedRequests());
  }

  /**
   * A disabled context's reaction doesn't run.
   */
  public function testDisabledContext(): void {
    $this->configureIndexer();
    $context = Context::load('index_content_blazegraph');
    $context->set('disabled', TRUE)->save();

    $this->createNode();
    $this->assertSame([], $this->queuedJobs());

    $context->set('disabled', FALSE)->save();
    $this->createNode();
    $this->assertCount(1, $this->queuedJobs());
  }

}
