<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\triplestore_indexer\Drush\Commands\TriplestoreQueueCommands;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests the triplestore-indexer:queue_triplestore Drush command.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class QueueCommandTest extends TriplestoreIndexerKernelTestBase {

  /**
   * The command.
   *
   * @var \Drupal\triplestore_indexer\Drush\Commands\TriplestoreQueueCommands
   */
  protected $command;

  /**
   * The command's console output.
   *
   * @var \Symfony\Component\Console\Output\BufferedOutput
   */
  protected $output;

  /**
   * The command's log messages, each "level: message".
   *
   * @var \ArrayObject
   */
  protected $log;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->log = new \ArrayObject();
    $logger = new DrushLoggerManager();
    $logger->add('test', new class($this->log) extends AbstractLogger {

      /**
       * Constructs the logger.
       */
      public function __construct(protected \ArrayObject $messages) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, $message, array $context = []): void {
        $this->messages[] = $level . ': ' . preg_replace('/\s+/', ' ', (string) $message);
      }

    });
    $this->output = new BufferedOutput();
    $this->command = new TriplestoreQueueCommands();
    $this->command->setLogger($logger);
    $this->command->setOutput($this->output);
  }

  /**
   * Writes a CSV file and returns its path.
   */
  protected function writeCsv(array $rows): string {
    $path = $this->container->get('file_system')->tempnam('temporary://', 'csv');
    $lines = array_merge(['id,operation'], array_map(fn($row) => implode(',', $row), $rows));
    file_put_contents($path, implode("\n", $lines) . "\n");
    return $path;
  }

  /**
   * Each operation queues a job for its entity, identified by "nid".
   */
  public function testQueueFromCsv(): void {
    $node = $this->createNode();
    $term = $this->createTerm(['name' => 'Subject']);
    $media = $this->createMedia(['name' => 'Scan']);
    $csv = $this->writeCsv([
      [$node->id(), 'index_node'],
      [$node->id(), 'delete_node'],
      [$media->id(), 'index_media'],
      [$media->id(), 'delete_media'],
      [$term->id(), 'index_taxonomy'],
      [$term->id(), 'delete_taxonomy'],
      [999, 'index_node'],
      [$node->id(), 'reindex_everything'],
      ['', 'index_node'],
    ]);

    $this->command->queueTriplestore('default', ['csv' => $csv]);

    $jobs = $this->queuedJobs();
    $this->assertCount(6, $jobs);
    $expected = [
      [$node->id(), 'node', 'insert'],
      [$node->id(), 'node', 'delete'],
      [$media->id(), 'media', 'insert'],
      [$media->id(), 'media', 'delete'],
      [$term->id(), 'taxonomy_term', 'insert'],
      [$term->id(), 'taxonomy_term', 'delete'],
    ];
    foreach ($expected as $i => [$id, $type, $action]) {
      $payload = $jobs[$i]['payload'];
      $this->assertSame('triplestore_index_job', $jobs[$i]['type']);
      $this->assertEquals($id, $payload['nid'] ?? NULL, "Job $i has the entity ID in nid.");
      $this->assertSame($type, $payload['type']);
      $this->assertSame($action, $payload['action']);
      $this->assertSame(5, $payload['max_tries']);
      $this->assertSame(100, $payload['retry_delay']);
    }
    $this->assertSame('Scan', $jobs[2]['payload']['media_name']);
    $this->assertSame('Subject', $jobs[5]['payload']['term_name']);

    $log = $this->log->getArrayCopy();
    $this->assertContains('success: Queued job index_node for ID ' . $node->id() . '.', $log);
    $this->assertContains('warning: Media with ID 999 not found. Skipping.', $log);
    $this->assertContains('warning: Media with ID ' . $node->id() . ' not found. Skipping.', $log);
  }

  /**
   * A missing file or queue queues nothing.
   */
  public function testMissingFileOrQueue(): void {
    $this->command->queueTriplestore('default', ['csv' => '/nonexistent.csv']);
    $this->assertStringContainsString('File not found: /nonexistent.csv', $this->output->fetch());

    $csv = $this->writeCsv([[$this->createNode()->id(), 'index_node']]);
    $this->command->queueTriplestore('no_such_queue', ['csv' => $csv]);
    $this->assertContains('error: Unable to load the queue no_such_queue.', $this->log->getArrayCopy());

    $this->assertSame([], $this->queuedJobs());
  }

}
