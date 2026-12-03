<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the requests of the triplestore_indexer.indexing service.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class IndexingServiceTest extends TriplestoreIndexerKernelTestBase {

  /**
   * The indexing service.
   *
   * @var \Drupal\triplestore_indexer\IndexingService
   */
  protected $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->service = $this->container->get('triplestore_indexer.indexing');
  }

  /**
   * The JSON-LD is read from the item's URI with the configured credentials.
   */
  public function testSerialization(): void {
    $this->scriptResponses(['_format=jsonld' => ['body' => '{"@graph":[]}']]);

    $this->configureIndexer();
    $body = $this->service->serialization(['nid' => 3, 'type' => 'node']);
    $this->assertSame('{"@graph":[]}', (string) $body);

    $this->configureIndexer([
      'method_of_auth' => 'digest',
      'admin_username' => 'indexer',
      'admin_password' => base64_encode('s3cret'),
    ]);
    $this->service->serialization(['nid' => 4, 'type' => 'taxonomy_term']);

    $this->configureIndexer(['method_of_auth' => 'jwt', 'jwt_token' => 'abc.def']);
    $this->service->serialization(['nid' => 5, 'type' => 'media']);

    $requests = $this->getScriptedRequests();
    $this->assertSame([
      self::BASE_URL . '/node/3?_format=jsonld',
      self::BASE_URL . '/taxonomy/term/4?_format=jsonld',
      self::BASE_URL . '/media/5?_format=jsonld',
    ], array_column($requests, 'uri'));
    $this->assertNull($requests[0]['auth']);
    $this->assertSame('', $requests[0]['authorization']);
    $this->assertSame(['indexer', 's3cret'], $requests[1]['auth']);
    $this->assertNull($requests[2]['auth']);
    $this->assertSame('Bearer abc.def', $requests[2]['authorization']);
  }

  /**
   * JSON-LD is built inside Drupal, for unpublished content too.
   */
  public function testJsonldBuiltWithoutRequest(): void {
    $this->mapArticleAuthor();
    $this->configureIndexer(['method_of_auth' => 'jwt', 'jwt_token' => 'abc']);
    $this->scriptResponses(['_format=jsonld' => ['status' => 403]]);
    $node = $this->createNode(['status' => FALSE]);
    $base_url = \Drupal::request()->getSchemeAndHttpHost();
    // As anonymous, who can't view the node.
    $this->setCurrentUser(new AnonymousUserSession());

    $graph = json_decode($this->service->getJsonld($node), TRUE)['@graph'];

    $this->assertSame([
      $base_url . '/node/' . $node->id() . '?_format=jsonld',
      $base_url . '/user/' . $node->getOwnerId() . '?_format=jsonld',
    ], array_column($graph, '@id'));
    $this->assertSame(['http://schema.org/Article'], $graph[0]['@type']);
    $this->assertSame([], $this->getScriptedRequests());
  }

  /**
   * A node's other components are every graph entry after the node.
   */
  public function testOtherComponentsOfNode(): void {
    $service = new RecordingIndexingService();
    $term = $this->createTerm();
    $node = $this->createNode();
    $ids = [
      self::BASE_URL . '/node/8?_format=jsonld',
      self::BASE_URL . '/user/2?_format=jsonld',
      self::BASE_URL . '/taxonomy/term/' . $term->id() . '?_format=jsonld',
      self::BASE_URL . '/taxonomy/term/' . $term->id(),
      'http://purl.org/coar/resource_type/c_c513',
    ];
    $service->jsonld = $this->jsonld($ids);

    // The node is given, or loaded from the payload.
    $payload = ['nid' => $node->id(), 'type' => 'node'];
    $this->assertSame(array_slice($ids, 1), $service->getOtherConmponentAssocNode($payload, $node));
    $this->assertSame(array_slice($ids, 1), $service->getOtherConmponentAssocNode($payload));
    $this->assertSame([
      ['jsonld', 'node:' . $node->id()],
      ['jsonld', 'node:' . $node->id()],
    ], $service->calls);

    $service->jsonld = $this->jsonld([$ids[0]]);
    $this->assertSame([], $service->getOtherConmponentAssocNode($payload));

    // A node that doesn't exist has none.
    $service->calls = [];
    $this->assertSame([], $service->getOtherConmponentAssocNode(['nid' => 99, 'type' => 'node']));
    $this->assertSame([], $service->calls);
  }

  /**
   * A term's other components are its owl:sameAs references.
   */
  public function testOtherComponentsOfTerm(): void {
    $service = new RecordingIndexingService();
    $term = $this->createTerm();
    $payload = ['nid' => $term->id(), 'type' => 'taxonomy_term'];
    $service->jsonld = $this->jsonld(['term'], [
      'http://www.w3.org/2002/07/owl#sameAs' => [
        ['@id' => 'http://id.loc.gov/vocabulary/1'],
      ],
      'http://schema.org/sameAs' => [['@id' => 'http://ignored']],
    ]);

    // Without an owl prefix in the RDF namespaces nothing is looked up.
    $this->assertSame([], $service->getOtherComponentAssocTaxonomyTerm($payload, $term));
    $this->assertSame([], $service->calls);

    $this->config('jsonld.settings')->set('rdf_namespaces', [
      ['prefix' => 'owl', 'namespace' => 'http://www.w3.org/2002/07/owl#'],
    ])->save();
    $this->assertSame(
      ['http://id.loc.gov/vocabulary/1'],
      $service->getOtherComponentAssocTaxonomyTerm($payload, $term)
    );
    $this->assertSame(
      ['http://id.loc.gov/vocabulary/1'],
      $service->getOtherComponentAssocTaxonomyTerm($payload)
    );
    $this->assertSame([
      ['jsonld', 'taxonomy_term:' . $term->id()],
      ['jsonld', 'taxonomy_term:' . $term->id()],
    ], $service->calls);
    $this->assertSame([], $service->getOtherComponentAssocTaxonomyTerm(['nid' => 99] + $payload));
  }

  /**
   * An unreachable triplestore gives FALSE, without PHP errors.
   */
  public function testUnreachableTriplestore(): void {
    // Nothing listens on the discard port.
    $this->configureIndexer(['server_url' => 'http://127.0.0.1:9/blazegraph']);
    $this->scriptResponses(['_format=jsonld' => ['body' => '{}']]);

    $this->assertFalse($this->service->post('{}'));
    $this->assertFalse($this->service->delete('<http://site.test/node/1>'));
    $this->assertFalse($this->service->put(['nid' => 1, 'type' => 'node'], '{}'));
    $this->assertNull($this->service->get([]));
  }

}
