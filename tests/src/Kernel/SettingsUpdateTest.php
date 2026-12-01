<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\Core\Config\Schema\SchemaCheckTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the post update that cleans up existing settings.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class SettingsUpdateTest extends TriplestoreIndexerKernelTestBase {

  use SchemaCheckTrait;

  /**
   * {@inheritdoc}
   *
   * The test stores settings that don't match the schema, as old sites do.
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * Settings saved by earlier versions are valid after the update.
   */
  public function testSitesSettings(): void {
    $name = 'triplestore_indexer.settings';
    // The settings of the collections site, as stored in its database.
    $this->config($name)->setData([
      '_core' => ['default_config_hash' => 'L5JWCI2elPSACDHdrzWEaWYduP6w6bjvSEyZ5EY36XY'],
      'server_url' => 'http://triplestore.test:8080/bigdata',
      'namespace' => 'collection3-D9',
      'method_of_auth' => 'jwt',
      'aqj_max_retries' => '5',
      'aqj_retry_delay' => '100',
      'admin_username' => NULL,
      'admin_password' => NULL,
      'advancedqueue_id' => 'triplestore',
      'triplestore_indexer' => NULL,
      'jwt_token' => 'header.payload.signature',
    ])->save(TRUE);
    $typed = $this->container->get('config.typed');
    $this->assertIsArray($this->checkConfigSchema($typed, $name, $this->config($name)->getRawData()));

    $this->container->get('module_handler')->loadInclude('triplestore_indexer', 'php', 'triplestore_indexer.post_update');
    triplestore_indexer_post_update_settings_schema();

    $data = $this->config($name)->getRawData();
    $this->assertArrayNotHasKey('triplestore_indexer', $data);
    $this->assertSame(5, $data['aqj_max_retries']);
    $this->assertSame(100, $data['aqj_retry_delay']);
    $this->assertSame('jwt', $data['method_of_auth']);
    $this->assertSame('header.payload.signature', $data['jwt_token']);
    $this->assertSame('triplestore', $data['advancedqueue_id']);
    $this->assertTrue($this->checkConfigSchema($typed, $name, $data));

    // Sites without the settings are left alone.
    $this->config($name)->delete();
    triplestore_indexer_post_update_settings_schema();
    $this->assertTrue($this->config($name)->isNew());
  }

}
