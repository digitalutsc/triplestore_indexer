<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\advancedqueue\Entity\Queue;
use Drupal\advancedqueue\Job;
use Drupal\advancedqueue\JobResult;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the triplestore_index_job job type.
 *
 * The triplestore is replaced by RecordingIndexingService, the site's
 * JSON-LD by scripted HTTP responses.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class IndexJobTest extends TriplestoreIndexerKernelTestBase {

  /**
   * Blazegraph's answer to a request that changed triples.
   */
  const MODIFIED = '<?xml version="1.0"?><data modified="4" milliseconds="12"/>';

  /**
   * Blazegraph's answer to a request that changed nothing.
   */
  const UNMODIFIED = '<?xml version="1.0"?><data modified="0" milliseconds="3"/>';

  /**
   * The indexing service with scripted triplestore responses.
   *
   * @var \Drupal\Tests\triplestore_indexer\Kernel\RecordingIndexingService
   */
  protected $service;

  /**
   * The file the PHP error log is written to.
   *
   * @var string
   */
  protected $errorLog;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->configureIndexer();
    $this->service = new RecordingIndexingService();
    $this->container->set('triplestore_indexer.indexing', $this->service);
    // The job writes exceptions to the PHP error log; keep them off stderr.
    $this->errorLog = $this->container->get('file_system')->tempnam(sys_get_temp_dir(), 'log');
    ini_set('error_log', $this->errorLog);
  }

  /**
   * Processes a job built from a payload.
   */
  protected function process(array $payload): JobResult {
    $payload += ['max_tries' => 5, 'retry_delay' => 100];
    $job = Job::create('triplestore_index_job', $payload);
    return $this->container->get('plugin.manager.advancedqueue_job_type')
      ->createInstance('triplestore_index_job')
      ->process($job);
  }

  /**
   * An insert posts the item's JSON-LD and succeeds when triples change.
   */
  public function testInsert(): void {
    $jsonld = $this->jsonld([self::BASE_URL . '/node/7?_format=jsonld']);
    $this->scriptResponses(['/node/7?_format=jsonld' => ['body' => $jsonld]]);
    $this->service->responses = [self::MODIFIED];

    $result = $this->process(['nid' => 7, 'type' => 'node', 'action' => 'insert']);

    $this->assertSame(Job::STATE_SUCCESS, $result->getState());
    $this->assertSame(self::MODIFIED, $result->getMessage());
    $this->assertSame([['post', $jsonld]], $this->service->calls);
  }

  /**
   * A translated link is an IRI, while the term's label keeps its language.
   */
  public function testInsertTranslatedTermLink(): void {
    $ids = [self::BASE_URL . '/taxonomy/term/3?_format=jsonld'];
    $same_as = 'http://www.w3.org/2002/07/owl#sameAs';
    $fields = [
      $same_as => [
        ['@language' => 'en', '@id' => 'https://example.org/terms/3'],
        ['@id' => 'https://example.org/terms/4'],
      ],
      'http://www.w3.org/2000/01/rdf-schema#label' => [
        ['@value' => 'Example', '@language' => 'en'],
      ],
    ];
    $this->scriptResponses([
      '/taxonomy/term/3?_format=jsonld' => ['body' => $this->jsonld($ids, $fields)],
    ]);
    $this->service->responses = [self::MODIFIED];

    $result = $this->process([
      'nid' => 3,
      'type' => 'taxonomy_term',
      'action' => 'insert',
    ]);

    $this->assertSame(Job::STATE_SUCCESS, $result->getState());
    unset($fields[$same_as][0]['@language']);
    $this->assertSame([['post', $this->jsonld($ids, $fields)]], $this->service->calls);
  }

  /**
   * Leave a document alone when JSON decoding would round another value.
   */
  public function testTermWithLargeInteger(): void {
    $jsonld = '{"@graph":[{"@id":"urn:term:3","urn:link":[{"@id":"urn:ref:3","@language":"en"}],"urn:count":[{"@value":123456789012345678901}]}]}';
    $this->scriptResponses(['_format=jsonld' => ['body' => $jsonld]]);
    $this->service->responses = [self::MODIFIED];

    $this->process(['nid' => 3, 'type' => 'taxonomy_term', 'action' => 'insert']);

    $this->assertSame([['post', $jsonld]], $this->service->calls);
  }

  /**
   * An insert that changes nothing fails, so it is retried.
   */
  public function testInsertUnmodified(): void {
    $this->scriptResponses(['_format=jsonld' => ['body' => '{}']]);
    $this->service->responses = [self::UNMODIFIED];

    $result = $this->process(['nid' => 7, 'type' => 'node', 'action' => 'insert']);

    $this->assertSame(Job::STATE_FAILURE, $result->getState());
    $this->assertSame(self::UNMODIFIED, $result->getMessage());
  }

  /**
   * An unreachable triplestore or an error page fails the job cleanly.
   */
  public function testInsertWithoutXmlAnswer(): void {
    $this->scriptResponses(['_format=jsonld' => ['body' => '{}']]);

    foreach ([FALSE, '', 'java.lang.RuntimeException: <b>broken</b>'] as $answer) {
      foreach (['insert', 'update'] as $action) {
        $this->service->responses = $action === 'update' ? [$answer, $answer, $answer] : [$answer];
        $result = $this->process([
          'nid' => 7,
          'type' => 'media',
          'action' => $action,
        ]);
        $this->assertSame(Job::STATE_FAILURE, $result->getState(), $action);
      }
    }
  }

  /**
   * An item whose JSON-LD can't be read fails without posting anything.
   */
  public function testInsertJsonldNotAvailable(): void {
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);

    $result = $this->process(['nid' => 7, 'type' => 'node', 'action' => 'insert']);

    $this->assertSame(Job::STATE_FAILURE, $result->getState());
    $this->assertStringContainsString('403', $result->getMessage());
    $this->assertSame([], $this->service->calls);
    $this->assertStringContainsString('403 Forbidden', file_get_contents($this->errorLog));
  }

  /**
   * An update deletes the old triples, then posts the new ones.
   */
  public function testUpdate(): void {
    $jsonld = $this->jsonld([self::BASE_URL . '/taxonomy/term/3?_format=jsonld']);
    $this->scriptResponses(['/taxonomy/term/3?_format=jsonld' => ['body' => $jsonld]]);

    // Triples stored under the JSON-LD URI.
    $this->service->responses = [self::MODIFIED, self::MODIFIED];
    $result = $this->process([
      'nid' => 3,
      'type' => 'taxonomy_term',
      'action' => 'update',
    ]);
    $this->assertSame(Job::STATE_SUCCESS, $result->getState());
    $this->assertSame([
      ['delete', '<' . self::BASE_URL . '/taxonomy/term/3?_format=jsonld>'],
      ['post', $jsonld],
    ], $this->service->calls);

    // Triples stored under the plain URI.
    $this->service->calls = [];
    $this->service->responses = [
      self::UNMODIFIED,
      self::MODIFIED,
      self::MODIFIED,
    ];
    $result = $this->process([
      'nid' => 3,
      'type' => 'taxonomy_term',
      'action' => 'update',
    ]);
    $this->assertSame(Job::STATE_SUCCESS, $result->getState());
    $this->assertSame([
      ['delete', '<' . self::BASE_URL . '/taxonomy/term/3?_format=jsonld>'],
      ['delete', '<' . self::BASE_URL . '/taxonomy/term/3>'],
      ['post', $jsonld],
    ], $this->service->calls);
  }

  /**
   * A delete removes the item and the components named in "others".
   */
  public function testDeleteWithOthers(): void {
    $this->service->responses = [self::MODIFIED, self::MODIFIED, self::MODIFIED];

    $result = $this->process([
      'nid' => 5,
      'type' => 'node',
      'action' => 'delete',
      'others' => ['http://site.test/user/1', 'http://site.test/taxonomy/term/2'],
    ]);

    $this->assertSame(Job::STATE_SUCCESS, $result->getState());
    $this->assertSame([
      ['delete', '<' . self::BASE_URL . '/node/5?_format=jsonld>'],
      ['delete', '<http://site.test/user/1>'],
      ['delete', '<http://site.test/taxonomy/term/2>'],
    ], $this->service->calls);
    $this->assertSame([], $this->getScriptedRequests());
  }

  /**
   * A delete falls back to the plain URI and needs no "others".
   */
  public function testDeleteWithoutOthers(): void {
    $this->service->responses = [self::UNMODIFIED, self::MODIFIED];

    $result = $this->process(['nid' => 9, 'type' => 'media', 'action' => 'delete']);

    $this->assertSame(Job::STATE_SUCCESS, $result->getState());
    $this->assertSame([
      ['delete', '<' . self::BASE_URL . '/media/9?_format=jsonld>'],
      ['delete', '<' . self::BASE_URL . '/media/9>'],
    ], $this->service->calls);

    // Nothing to delete under either URI.
    $this->service->calls = [];
    $this->service->responses = [self::UNMODIFIED, self::UNMODIFIED];
    $result = $this->process([
      'nid' => 9,
      'type' => 'media',
      'action' => '[Update] delete if exist',
    ]);
    $this->assertSame(Job::STATE_FAILURE, $result->getState());
    $this->assertCount(2, $this->service->calls);

    // An unreachable triplestore.
    $this->service->responses = [];
    $result = $this->process(['nid' => 9, 'type' => 'media', 'action' => 'delete']);
    $this->assertSame(Job::STATE_FAILURE, $result->getState());
  }

  /**
   * A job without a known action fails.
   */
  public function testUnknownAction(): void {
    $result = $this->process(['nid' => 1, 'type' => 'node', 'action' => 'bogus']);
    $this->assertSame(Job::STATE_FAILURE, $result->getState());
    $this->assertSame('No action assigned.', $result->getMessage());
    $this->assertSame([], $this->service->calls);
  }

  /**
   * A failed job is retried as the payload's retry settings say.
   */
  public function testRetrySettingsFromPayload(): void {
    $this->scriptResponses(['_format=jsonld' => ['body' => '{}']]);
    $queue = Queue::load('default');
    $processor = $this->container->get('advancedqueue.processor');

    $job = Job::create('triplestore_index_job', [
      'nid' => 1,
      'type' => 'node',
      'action' => 'insert',
      'max_tries' => 1,
      'retry_delay' => 30,
    ]);
    $queue->enqueueJob($job);
    $before = $this->container->get('datetime.time')->getCurrentTime();
    $processor->processJob($queue->getBackend()->claimJob(), $queue);

    $job = $queue->getBackend()->loadJob($job->getId());
    $this->assertSame(Job::STATE_QUEUED, $job->getState());
    $this->assertEquals(1, $job->getNumRetries());
    $this->assertGreaterThanOrEqual($before + 30, $job->getAvailableTime());

    // The one retry is used up: the job fails for good.
    $this->container->get('database')->update('advancedqueue')
      ->fields(['available' => $before])
      ->condition('job_id', $job->getId())
      ->execute();
    $processor->processJob($queue->getBackend()->claimJob(), $queue);
    $job = $queue->getBackend()->loadJob($job->getId());
    $this->assertSame(Job::STATE_FAILURE, $job->getState());
  }

}
