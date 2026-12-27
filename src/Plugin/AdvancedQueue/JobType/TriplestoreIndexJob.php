<?php

namespace Drupal\triplestore_indexer\Plugin\AdvancedQueue\JobType;

use Drupal\advancedqueue\Job;
use Drupal\advancedqueue\JobResult;
use Drupal\advancedqueue\Plugin\AdvancedQueue\JobType\JobTypeBase;
use Drupal\triplestore_indexer\IndexingService;
use Drupal\triplestore_indexer\TripleStoreIndexingInterface;

/**
 * Advanced Queue Job definition.
 *
 * @AdvancedQueueJobType(
 *   id = "triplestore_index_job",
 *   label = @Translation("Triplestore Indexing"),
 * )
 */
class TriplestoreIndexJob extends JobTypeBase {

  /**
   * {@inheritdoc}
   */
  public function process(Job $job) {
    try {
      global $base_url;
      $payload = $job->getPayload();

      // Set retry config.
      $this->pluginDefinition['max_retries'] = $payload['max_tries'];
      $this->pluginDefinition['retry_delay'] = $payload['retry_delay'];

      $service = \Drupal::service('triplestore_indexer.indexing');

      switch ($payload['action']) {
        case "insert":
          // For insert.
          $data = $this->getIndexData($service, $payload);
          $response = $service->post($data);
          $result = IndexingService::parseResponse($response);
          break;

        case "update":
          // For update.
          $data = $this->getIndexData($service, $payload);
          $response = $service->put($payload, $data);
          $result = IndexingService::parseResponse($response);
          break;

        case "delete":
        case '[Update] delete if exist':
          // For delete.
          $nid = $payload['nid'];
          $type = str_replace("_", "/", $payload['type']);

          $urijld = "<$base_url/$type/$nid" . '?_format=jsonld>';
          $response = $service->delete($urijld);
          $result = IndexingService::parseResponse($response);

          if (!$result || $result['modified'] <= 0) {
            $uri = "<$base_url/$type/$nid" . '>';
            $response = $service->delete($uri);
            $result = IndexingService::parseResponse($response);
          }

          // Delete terms and author associated with the deleting node.
          if (is_array($payload['others'] ?? NULL)) {
            foreach ($payload['others'] as $ouri) {
              if (isset($ouri)) {
                $response = $service->delete("<$ouri>");
              }
            }
          }
          break;

        default:
          return JobResult::failure("No action assigned.");

      }

      if ($result && $result['modified'] > 0 && $result['milliseconds'] > 0) {
        return JobResult::success($response);
      }
      else {
        return JobResult::failure($response);
      }
    }
    catch (\Exception $e) {
      print_log($e->getMessage());
      return JobResult::failure($e->getMessage());
    }
  }

  /**
   * Gets the JSON-LD to index, correcting translated term links.
   *
   * Islandora can turn a translated link's @value into an @id but keep
   * its @language. Blazegraph expects a language tag only on a literal.
   */
  private function getIndexData(TripleStoreIndexingInterface $service, array $payload): string {
    $data = (string) $service->serialization($payload);
    if ($payload['type'] !== 'taxonomy_term' || strpos($data, '"@language"') === FALSE) {
      return $data;
    }

    $document = json_decode($data);
    $graph = $document->{'@graph'} ?? NULL;
    if (!is_array($graph) || !is_string($graph[0]->{'@id'} ?? NULL)) {
      return $data;
    }

    // Only rewrite documents that round-trip through the JSON-LD encoder.
    // In particular, do not round large integers in unrelated fields.
    if (json_encode($document, JSON_PRESERVE_ZERO_FRACTION) !== $data) {
      return $data;
    }
    $changed = FALSE;
    foreach ($graph[0] as $property => $values) {
      if (strpos($property, '@') === 0 || !is_array($values)) {
        continue;
      }
      foreach ($values as $value) {
        if (!is_object($value) || count((array) $value) !== 2) {
          continue;
        }
        if (is_string($value->{'@id'} ?? NULL) && is_string($value->{'@language'} ?? NULL)) {
          unset($value->{'@language'});
          $changed = TRUE;
        }
      }
    }
    return $changed ? json_encode($document, JSON_PRESERVE_ZERO_FRACTION) : $data;
  }

}
