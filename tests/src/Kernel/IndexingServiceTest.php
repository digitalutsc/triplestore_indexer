<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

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
   * A node's other components are every graph entry after the node.
   */
  public function testOtherComponentsOfNode(): void {
    $term = $this->createTerm();
    $this->configureIndexer(['method_of_auth' => 'jwt', 'jwt_token' => 'abc']);
    $ids = [
      self::BASE_URL . '/node/8?_format=jsonld',
      self::BASE_URL . '/user/2?_format=jsonld',
      self::BASE_URL . '/taxonomy/term/' . $term->id() . '?_format=jsonld',
      self::BASE_URL . '/taxonomy/term/' . $term->id(),
      'http://purl.org/coar/resource_type/c_c513',
    ];
    $this->scriptResponses(['/node/8?_format=jsonld' => ['body' => $this->jsonld($ids)]]);

    $others = $this->service->getOtherConmponentAssocNode(['nid' => 8, 'type' => 'node']);

    $this->assertSame(array_slice($ids, 1), $others);
    $this->assertSame('Bearer abc', $this->getScriptedRequests()[0]['authorization']);

    $this->scriptResponses(['/node/8?_format=jsonld' => ['body' => $this->jsonld([$ids[0]])]]);
    $this->assertSame([], $this->service->getOtherConmponentAssocNode(['nid' => 8, 'type' => 'node']));
  }

  /**
   * A term's other components are its owl:sameAs references.
   */
  public function testOtherComponentsOfTerm(): void {
    $payload = ['nid' => 6, 'type' => 'taxonomy_term'];
    $this->configureIndexer([
      'method_of_auth' => 'digest',
      'admin_username' => 'indexer',
      'admin_password' => base64_encode('pw'),
    ]);
    $this->scriptResponses([
      '/taxonomy/term/6?_format=jsonld' => [
        'body' => $this->jsonld(['term'], [
          'http://www.w3.org/2002/07/owl#sameAs' => [
            ['@id' => 'http://id.loc.gov/vocabulary/1'],
          ],
          'http://schema.org/sameAs' => [['@id' => 'http://ignored']],
        ]),
      ],
    ]);

    // Without an owl prefix in the RDF namespaces nothing is looked up.
    $this->assertSame([], $this->service->getOtherComponentAssocTaxonomyTerm($payload));
    $this->assertSame([], $this->getScriptedRequests());

    $this->config('jsonld.settings')->set('rdf_namespaces', [
      ['prefix' => 'owl', 'namespace' => 'http://www.w3.org/2002/07/owl#'],
    ])->save();
    $this->assertSame(
      ['http://id.loc.gov/vocabulary/1'],
      $this->service->getOtherComponentAssocTaxonomyTerm($payload)
    );
    $this->assertSame(['indexer', 'pw'], $this->getScriptedRequests()[0]['auth']);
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
