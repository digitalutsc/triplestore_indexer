<?php

// phpcs:disable -- Generic.PHP.DeprecatedFunctions.Deprecated

namespace Drupal\triplestore_indexer;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\serialization\Normalizer\CacheableNormalizerInterface;

/**
 * Class IndexingService definition.
 */
class IndexingService implements TripleStoreIndexingInterface {

  /**
   * Implements Serialization.
   */
  public function serialization(array $payload) {
    global $base_url;
    $nid = $payload['nid'];
    $type = str_replace("_", "/", $payload['type']);

    // Make GET request to any content with _format=jsonld.
    $config = \Drupal::config('triplestore_indexer.settings');
    $uri = "$base_url/$type/$nid" . '?_format=jsonld';
    switch ($config->get("method_of_auth")) {
      case 'digest':
        $headers = [
          'auth' => [$config->get('admin_username'), base64_decode($config->get('admin_password'))],
        ];
        $request = \Drupal::httpClient()->get($uri, $headers);
        break;

      case 'jwt':
        $headers = [
          'Authorization' => 'Bearer ' . $config->get('jwt_token'),
        ];
        $request = \Drupal::httpClient()->get($uri, ['headers' => $headers]);
        break;

      default:
        $request = \Drupal::httpClient()->get($uri);
        break;
    }
    $graph = $request->getBody();
    return $graph;
  }

  /**
   * Parses a triplestore answer.
   *
   * @param mixed $response
   *   The answer of post() or delete(): a string, or FALSE when the request
   *   failed.
   *
   * @return \SimpleXMLElement|false
   *   The answer's XML, or FALSE when it isn't XML.
   */
  public static function parseResponse($response) {
    if (!is_string($response) || $response === '') {
      return FALSE;
    }
    $use_errors = libxml_use_internal_errors(TRUE);
    $result = simplexml_load_string($response);
    libxml_clear_errors();
    libxml_use_internal_errors($use_errors);
    return $result;
  }

  /**
   * Builds an entity's JSON-LD inside Drupal.
   *
   * The same serializer and normalizers as the entity's ?_format=jsonld
   * route, without a request to the site: no credentials are needed, it
   * works for unpublished content, and for an entity that is being deleted.
   * Field access is checked for the current user, as the route does.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   *
   * @return string
   *   The JSON-LD document.
   */
  public function getJsonld(EntityInterface $entity) {
    return \Drupal::service('serializer')->serialize($entity, 'jsonld', [
      CacheableNormalizerInterface::SERIALIZATION_CONTEXT_CACHEABILITY => new CacheableMetadata(),
    ]);
  }

  /**
   * Loads the entity a payload names.
   *
   * @param array $payload
   *   A job payload, with the entity ID in "nid" and its type in "type".
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL when it doesn't exist.
   */
  protected function loadEntity(array $payload) {
    return \Drupal::entityTypeManager()->getStorage($payload['type'])->load($payload['nid']);
  }

  /**
   * Load other data associated with a node s.t author, taxonomy terms.
   *
   * @param array $payload
   *   A job payload, with the node ID in "nid".
   * @param \Drupal\Core\Entity\EntityInterface|null $entity
   *   The node; loaded from the payload when not given. Pass it when the
   *   node is being deleted.
   *
   * @return string[]
   *   The @id of every component of the node's JSON-LD graph but the node.
   */
  public function getOtherConmponentAssocNode(array $payload, ?EntityInterface $entity = NULL) {
    $entity = $entity ?? $this->loadEntity($payload);
    if (!$entity) {
      return [];
    }

    // Get the node's JSON-LD.
    $graph = ((array) json_decode($this->getJsonld($entity)))['@graph'];
    $others = [];
    for ($i = 1; $i < count($graph); $i++) {
      $component = (array) $graph[$i];
      if (strpos($component['@id'], '/taxonomy/term/') !== FALSE) {
        $vocal = get_vocabulary_from_termid(get_termid_from_uri($component['@id']));
        if (isset($vocal)) {
          array_push($others, $component['@id']);
        }
      }
      else {
        array_push($others, $component['@id']);
      }
    }
    return $others;
  }

  /**
   * Load other data associated with a taxonomy term.
   *
   * @param array $payload
   *   A job payload, with the term ID in "nid".
   * @param \Drupal\Core\Entity\EntityInterface|null $entity
   *   The term; loaded from the payload when not given. Pass it when the
   *   term is being deleted.
   *
   * @return string[]
   *   The @id of each owl:sameAs reference of the term.
   */
  public function getOtherComponentAssocTaxonomyTerm(array $payload, ?EntityInterface $entity = NULL) {
    $others = [];
    $rdf_namespaces = rdf_get_namespaces();
    if (isset($rdf_namespaces['owl'])) {
      $entity = $entity ?? $this->loadEntity($payload);
      if (!$entity) {
        return [];
      }

      // Get the term's JSON-LD.
      $data = json_decode($this->getJsonld($entity), TRUE)['@graph'][0];

      // Append the id referenced by the owl:sameAs property.
      $sameAsProperty = $rdf_namespaces['owl'] . 'sameAs';
      if (isset($data[$sameAsProperty])) {
        foreach ($data[$sameAsProperty] as $i => $ref) {
          array_push($others, $data[$sameAsProperty][$i]['@id']);
        }
      }
    }
    return $others;
  }

  /**
   * POST request.
   */
  public function post(string $data) {
    $config = \Drupal::config('triplestore_indexer.settings');
    $server = $config->get("server_url");
    $namespace = $config->get("namespace");

    $curl = curl_init();
    $opts = [
      CURLOPT_URL => "$server/namespace/$namespace/sparql",
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_ENCODING => '',
      CURLOPT_MAXREDIRS => 10,
      CURLOPT_TIMEOUT => 0,
      CURLOPT_FOLLOWLOCATION => TRUE,
      CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
      CURLOPT_CUSTOMREQUEST => 'POST',
      CURLOPT_POSTFIELDS => $data,
      CURLOPT_HTTPHEADER => [
        'Content-type: application/ld+json',
      ],
    ];
    curl_setopt_array($curl, $opts);

    $response = curl_exec($curl);
    return $response;
  }

  /**
   * GET request.
   */
  public function get(array $payload) {
    // @todo Implement get() method.
  }

  /**
   * PUT request.
   */
  public function put(array $payload, $data) {
    global $base_url;

    $nid = $payload['nid'];
    $type = str_replace("_", "/", $payload['type']);

    // Delete previously triples indexed.
    $urijld = "<$base_url/$type/$nid" . '?_format=jsonld>';
    $response = $this->delete($urijld);

    // Check ?s may be insert with uri with ?_format=jsonld.
    $result = static::parseResponse($response);
    if (!$result || $result['modified'] <= 0) {
      $uri = "<$base_url/$type/$nid>";
      $response = $this->delete($uri);
    }

    // Index with updated content.
    if (isset($response)) {
      $insert = $this->post($data);
    }
    return $insert;
  }

  /**
   * DELETE request.
   */
  public function delete(string $uri) {
    $curl = curl_init();

    $config = \Drupal::config('triplestore_indexer.settings');
    $server = $config->get("server_url");
    $namespace = $config->get("namespace");

    $opts = [

      CURLOPT_URL => "$server/namespace/$namespace/sparql?s=" . urlencode($uri),
      CURLOPT_RETURNTRANSFER => TRUE,
      CURLOPT_ENCODING => '',
      CURLOPT_MAXREDIRS => 10,
      CURLOPT_TIMEOUT => 0,
      CURLOPT_FOLLOWLOCATION => TRUE,
      CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
      CURLOPT_CUSTOMREQUEST => 'DELETE',
      CURLOPT_POSTFIELDS => "",
      CURLOPT_HTTPHEADER => [
        'Content-type: text/plain',
      ],
    ];
    curl_setopt_array($curl, $opts);

    $response = curl_exec($curl);
    return $response;
  }

}
