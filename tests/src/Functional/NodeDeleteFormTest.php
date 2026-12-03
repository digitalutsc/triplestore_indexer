<?php

namespace Drupal\Tests\triplestore_indexer\Functional;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\rest\Entity\RestResourceConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests deleting nodes with their delete form.
 *
 * Anyone allowed to delete a node can delete it, published or not, whatever
 * the triplestore settings. The delete job's other components come from the
 * node's JSON-LD, built inside Drupal: no request to the site, no stored
 * password.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class NodeDeleteFormTest extends TriplestoreIndexerBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['dblog', 'rest'];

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
    $this->mapArticleAuthor();
    $this->editor = $this->drupalCreateUser(['bypass node access']);
    $this->drupalLogin($this->editor);
  }

  /**
   * Creates a node by the editor.
   */
  protected function createArticle(bool $published = TRUE): NodeInterface {
    $node = Node::create([
      'type' => 'article',
      'title' => $this->randomMachineName(),
      'status' => $published,
      'uid' => $this->editor->id(),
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
    $error = $this->getSession()->getPage()->find('css', '[aria-label="Error message"]');
    $this->assertNull($error, 'The delete was refused: ' . $error?->getText());
  }

  /**
   * Asserts whether a node still exists.
   */
  protected function assertNodeExists(NodeInterface $node, bool $exists): void {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame($exists, Node::load($node->id()) !== NULL);
  }

  /**
   * Returns the JSON-LD URI of the editor.
   */
  protected function editorUri(): string {
    return $this->baseUrl . '/user/' . $this->editor->id() . '?_format=jsonld';
  }

  /**
   * Asserts the one queued job and clears the queue.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The deleted node.
   * @param string[]|null $others
   *   The expected other components, NULL when there should be none.
   */
  protected function assertDeleteJob(NodeInterface $node, ?array $others): void {
    $jobs = $this->queuedJobs();
    $this->assertCount(1, $jobs);
    $expected = [
      'nid' => $node->id(),
      'type' => 'node',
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
   * The job's components are those of the node's ?_format=jsonld page.
   */
  public function testComponentsMatchJsonldRoute(): void {
    // The route as sites have it: JSON-LD for logged-in users.
    RestResourceConfig::load('entity.node')?->delete();
    RestResourceConfig::create([
      'id' => 'entity.node',
      'plugin_id' => 'entity:node',
      'granularity' => 'resource',
      'configuration' => [
        'methods' => ['GET'],
        'formats' => ['jsonld'],
        'authentication' => ['cookie'],
      ],
    ])->save();
    $this->container->get('router.builder')->rebuild();
    $this->configureIndexer();
    $node = $this->createArticle();
    $this->clearJobs();

    // What the module used to request before deleting the node.
    $this->scriptResponses([]);
    $graph = json_decode($this->drupalGet('node/' . $node->id(), [
      'query' => ['_format' => 'jsonld'],
    ]), TRUE)['@graph'];
    $this->assertSession()->statusCodeEquals(200);
    $route_others = array_slice(array_column($graph, '@id'), 1);
    $this->assertSame([$this->editorUri()], $route_others);

    // No request is needed any more.
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);
    $this->deleteWithForm($node);

    $this->assertSession()->pageTextContains('has been deleted');
    $this->assertNodeExists($node, FALSE);
    $this->assertDeleteJob($node, $route_others);
    $this->assertSame([], $this->getScriptedRequests());
  }

  /**
   * Unpublished and published nodes are deleted whatever the auth settings.
   *
   * No password is stored, as on the sites using Basic Authentication or
   * JWT whose settings hold "admin_password: null".
   */
  public function testDeleteWithoutPassword(): void {
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);
    foreach ([
      ['method_of_auth' => '-1'],
      ['method_of_auth' => 'digest', 'admin_username' => 'indexer', 'admin_password' => NULL],
      ['method_of_auth' => 'jwt', 'jwt_token' => 'abc.def', 'admin_password' => NULL],
    ] as $settings) {
      $this->configureIndexer($settings);
      foreach ([FALSE, TRUE] as $published) {
        $node = $this->createArticle($published);
        $this->clearJobs();

        $this->deleteWithForm($node);

        $this->assertSession()->pageTextContains('has been deleted');
        $this->assertNodeExists($node, FALSE);
        $this->assertDeleteJob($node, [$this->editorUri()]);
      }
    }
    $this->assertSame([], $this->getScriptedRequests());
  }

  /**
   * A node is deleted while its JSON-LD can be neither fetched nor built.
   */
  public function testJsonldNotAvailable(): void {
    $this->configureIndexer(['method_of_auth' => 'jwt', 'jwt_token' => 'abc']);
    $this->scriptResponses([
      '_format=jsonld' => [
        'errno' => 7,
        'message' => 'cURL error 7: Failed to connect to the site',
      ],
    ]);
    $this->breakJsonld('Normalizer failed');
    $published = $this->createArticle();
    $unpublished = $this->createArticle(FALSE);
    $this->clearJobs();

    $this->deleteWithForm($published);
    $this->assertSession()->pageTextContains('has been deleted');
    $this->assertNodeExists($published, FALSE);
    $this->assertDeleteJob($published, NULL);

    $this->deleteWithForm($unpublished);
    $this->assertSession()->pageTextContains('has been deleted');
    $this->assertNodeExists($unpublished, FALSE);
    $this->assertDeleteJob($unpublished, NULL);

    $warning = 'The triplestore delete job for node %d was queued without the other components of its JSON-LD (Normalizer failed).';
    $this->assertSame([
      sprintf($warning, $published->id()),
      sprintf($warning, $unpublished->id()),
    ], $this->loggedWarnings());
  }

}
