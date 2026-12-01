<?php

namespace Drupal\Tests\triplestore_indexer\Functional;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the check the module adds to node delete forms.
 *
 * Before a node is deleted, the module reads its JSON-LD the way the delete
 * job will, and keeps the node when that fails.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class NodeDeleteFormTest extends TriplestoreIndexerBrowserTestBase {

  /**
   * The editor deleting nodes.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->editor = $this->drupalCreateUser(['bypass node access']);
    $this->drupalLogin($this->editor);
  }

  /**
   * Creates a node.
   */
  protected function createArticle(bool $published = TRUE): NodeInterface {
    $node = Node::create([
      'type' => 'article',
      'title' => $this->randomMachineName(),
      'status' => $published,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Submits a node's delete form.
   */
  protected function deleteWithForm(NodeInterface $node): void {
    $this->drupalGet('node/' . $node->id() . '/delete');
    $this->submitForm([], 'Delete');
  }

  /**
   * Asserts whether a node still exists.
   */
  protected function assertNodeExists(NodeInterface $node, bool $exists): void {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame($exists, Node::load($node->id()) !== NULL);
  }

  /**
   * Before the module is set up, nodes are deleted without any check.
   */
  public function testNotConfigured(): void {
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);
    $published = $this->createArticle();
    $unpublished = $this->createArticle(FALSE);

    $this->deleteWithForm($published);
    $this->assertSession()->pageTextContains('has been deleted');
    $this->deleteWithForm($unpublished);
    $this->assertSession()->pageTextContains('has been deleted');

    $this->assertNodeExists($published, FALSE);
    $this->assertNodeExists($unpublished, FALSE);
    $this->assertSame([], $this->getScriptedRequests());
    $this->assertSame([], $this->queuedJobs());
  }

  /**
   * A readable node is deleted and a delete job is queued.
   */
  public function testDeleteQueuesJob(): void {
    $this->configureIndexer();
    $node = $this->createArticle();
    $this->clearJobs();
    $base_url = $this->baseUrl;
    $node_uri = $base_url . '/node/' . $node->id() . '?_format=jsonld';
    $user_uri = $base_url . '/user/' . $this->editor->id() . '?_format=jsonld';
    $this->scriptResponses([
      '_format=jsonld' => ['body' => $this->jsonld([$node_uri, $user_uri])],
    ]);

    $this->deleteWithForm($node);

    $this->assertSession()->pageTextContains('has been deleted');
    $this->assertNodeExists($node, FALSE);
    // Once by the form check, once to find the components to delete.
    $this->assertSame([$node_uri, $node_uri], array_column($this->getScriptedRequests(), 'uri'));
    $jobs = $this->queuedJobs();
    $this->assertCount(1, $jobs);
    $this->assertEquals([
      'nid' => $node->id(),
      'type' => 'node',
      'action' => 'delete',
      'max_tries' => 5,
      'retry_delay' => 100,
      'others' => [$user_uri],
    ], $jobs[0]['payload']);
  }

  /**
   * A node whose JSON-LD is forbidden is kept, with a pointer to settings.
   */
  public function testForbiddenJsonld(): void {
    $this->configureIndexer();
    $node = $this->createArticle();
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);

    $this->deleteWithForm($node);

    $this->assertSession()->pageTextContains('Access Control is in place for this item. Click here to add authentication to Triplestore Indexer in order to proceed deletion.');
    $this->assertSession()->linkByHrefExists('admin/config/triplestore_indexer/configuration');
    $this->assertNodeExists($node, TRUE);
  }

  /**
   * A node whose JSON-LD can't be fetched at all is kept, with the error.
   */
  public function testUnreachableJsonld(): void {
    $this->configureIndexer();
    $node = $this->createArticle();
    $this->scriptResponses([
      '_format=jsonld' => [
        'errno' => 7,
        'message' => 'cURL error 7: Failed to connect to the site',
      ],
    ]);

    $this->deleteWithForm($node);

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('An error occurred: cURL error 7: Failed to connect to the site');
    $this->assertNodeExists($node, TRUE);

    $this->scriptResponses(['_format=jsonld' => ['status' => 503, 'body' => 'Down']]);
    $this->deleteWithForm($node);
    $this->assertSession()->pageTextContains('An error occurred: Server error');
    $this->assertNodeExists($node, TRUE);
  }

  /**
   * Unpublished nodes are read with the configured password.
   */
  public function testUnpublishedNode(): void {
    $this->configureIndexer();
    $node = $this->createArticle(FALSE);
    $this->scriptResponses(['_format=jsonld' => ['body' => $this->jsonld(['node'])]]);

    $this->deleteWithForm($node);
    $this->assertSession()->pageTextContains('Unable to authenticate for unpublished content deletion. Admin password not configured in triplestore settings.');
    $this->assertNodeExists($node, TRUE);
    $this->assertSame([], $this->getScriptedRequests());

    $this->configureIndexer([
      'method_of_auth' => 'digest',
      'admin_username' => 'indexer',
      'admin_password' => base64_encode('pw'),
    ]);
    $this->deleteWithForm($node);
    $this->assertSession()->pageTextContains('has been deleted');
    $this->assertNodeExists($node, FALSE);
    $requests = $this->getScriptedRequests();
    $this->assertSame([$this->editor->getAccountName(), 'pw'], $requests[0]['auth']);
    $this->assertSame(['indexer', 'pw'], $requests[1]['auth']);
  }

}
