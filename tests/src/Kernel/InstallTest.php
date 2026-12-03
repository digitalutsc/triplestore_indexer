<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\context\Entity\Context;
use Drupal\system\Entity\Action;
use Drupal\Tests\SchemaCheckTestTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the module's default configuration against its schema.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class InstallTest extends TriplestoreIndexerKernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * The module installs its actions and contexts, all valid.
   */
  public function testDefaultConfig(): void {
    $actions = [
      'index_node_to_triplestore_advancedqueue' => 'node',
      'delete_node_in_triplestore_advancedqueue' => 'node',
      'index_media_to_triplestore_advancedqueue' => 'media',
      'delete_media_in_triplestore_advancedqueue' => 'media',
      'index_taxonomy_term_to_triplestore_advancedqueue' => 'taxonomy_term',
      'delete_taxonomy_term_in_triplestore_advancedqueue' => 'taxonomy_term',
    ];
    foreach ($actions as $id => $type) {
      $action = Action::load($id);
      $this->assertSame($type, $action->getType(), $id);
      $this->assertSame($id, $action->getPlugin()->getPluginId());
      $this->assertConfigSchemaByName("system.action.$id");
    }

    $contexts = [
      'index_content_blazegraph' => 'index_node_to_triplestore_advancedqueue',
      'index_media_blazegraph' => 'index_media_to_triplestore_advancedqueue',
      'index_taxonomy_terms_blazegraph' => 'index_taxonomy_term_to_triplestore_advancedqueue',
      'delete_repository_content_blazegraph' => 'delete_node_in_triplestore_advancedqueue',
      'delete_media_blazegraph' => 'delete_media_in_triplestore_advancedqueue',
      'delete_taxonomy_terms_from_blazegraph' => 'delete_taxonomy_term_in_triplestore_advancedqueue',
    ];
    foreach ($contexts as $id => $action) {
      $reactions = Context::load($id)->getReactions()->getConfiguration();
      $this->assertSame($action, reset($reactions)['actions'], $id);
      $this->assertConfigSchemaByName("context.context.$id");
    }

    $this->assertConfigSchemaByName('triplestore_indexer.settings');
    // Nothing is indexed until a queue is chosen on the settings form.
    $this->assertNull($this->config('triplestore_indexer.settings')->get('advancedqueue_id'));
  }

  /**
   * Every setting the form stores has a schema.
   */
  public function testSettingsSchema(): void {
    // As the settings form saves them for each authentication method.
    $this->configureIndexer([
      'method_of_auth' => 'digest',
      'admin_username' => 'indexer',
      'admin_password' => base64_encode('pw'),
    ]);
    $this->assertConfigSchemaByName('triplestore_indexer.settings');
    $this->configureIndexer([
      'method_of_auth' => 'jwt',
      'jwt_token' => 'header.payload.signature',
    ]);
    $this->assertConfigSchemaByName('triplestore_indexer.settings');
    $this->configureIndexer([
      'method_of_auth' => '-1',
      'admin_username' => NULL,
      'admin_password' => NULL,
      'jwt_token' => NULL,
      'aqj_max_retries' => '3',
      'aqj_retry_delay' => '60',
    ]);
    $this->assertConfigSchemaByName('triplestore_indexer.settings');
    $this->assertSame(3, $this->config('triplestore_indexer.settings')->get('aqj_max_retries'));
  }

}
