<?php

namespace Drupal\Tests\triplestore_indexer\Functional;

use Drupal\advancedqueue\Entity\Queue;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form at /admin/config/triplestore_indexer/configuration.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class SettingsFormTest extends TriplestoreIndexerBrowserTestBase {

  /**
   * The settings form path.
   */
  const PATH = 'admin/config/triplestore_indexer/configuration';

  /**
   * A server URL the scripted responses answer.
   */
  const SERVER = 'http://triplestore.test/blazegraph';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
  }

  /**
   * Fills in and submits the form.
   */
  protected function submitSettings(array $edit = []): void {
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + [
      'server_url' => self::SERVER,
      'namespace' => 'kb',
      'select-auth-method' => '-1',
      'advancedqueue_id' => 'default',
      'number-of-retries' => '3',
      'retries-delay' => '60',
    ], 'Save Configuration');
  }

  /**
   * Only administrators reach the form.
   */
  public function testAccess(): void {
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Triplestore Indexer');
    $this->assertSession()->fieldValueEquals('advancedqueue_id', 'default');
    $this->assertSession()->fieldValueEquals('number-of-retries', '5');
    $this->assertSession()->fieldValueEquals('retries-delay', '100');

    $this->drupalLogin($this->drupalCreateUser(['access content']));
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogout();
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Saving checks the server and stores the settings.
   */
  public function testSave(): void {
    $this->scriptResponses(['triplestore.test' => ['status' => 200]]);
    $this->submitSettings();

    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame(
      [['method' => 'GET', 'uri' => self::SERVER, 'auth' => NULL, 'authorization' => '']],
      $this->getScriptedRequests()
    );
    $config = $this->config('triplestore_indexer.settings');
    $this->assertSame(self::SERVER, $config->get('server_url'));
    $this->assertSame('kb', $config->get('namespace'));
    $this->assertSame('-1', $config->get('method_of_auth'));
    $this->assertSame(3, $config->get('aqj_max_retries'));
    $this->assertSame(60, $config->get('aqj_retry_delay'));
    $this->assertSame('default', $config->get('advancedqueue_id'));

    $this->drupalGet(self::PATH);
    $this->assertSession()->fieldValueEquals('server_url', self::SERVER);
    $this->assertSession()->fieldValueEquals('namespace', 'kb');
    $this->assertSession()->fieldValueEquals('number-of-retries', '3');
    $this->assertSession()->pageTextContains('None.');
  }

  /**
   * Basic authentication stores the password once, encoded.
   */
  public function testBasicAuthentication(): void {
    $this->scriptResponses(['triplestore.test' => ['status' => 200]]);
    // The Ajax callback shows the credential fields for the chosen method.
    $this->configureIndexer(['method_of_auth' => 'digest']);

    $this->submitSettings([
      'select-auth-method' => 'digest',
      'admin_username' => 'indexer',
      'admin_password' => 'secret',
    ]);
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('triplestore_indexer.settings');
    $this->assertSame('indexer', $config->get('admin_username'));
    $this->assertSame(base64_encode('secret'), $config->get('admin_password'));

    // The stored password is kept on the next save.
    $this->drupalGet(self::PATH);
    $this->assertSession()->elementAttributeContains('css', 'input[name="admin_password"]', 'readonly', 'readonly');
    $this->submitForm(['admin_username' => 'other'], 'Save Configuration');
    $config = $this->config('triplestore_indexer.settings');
    $this->assertSame('other', $config->get('admin_username'));
    $this->assertSame(base64_encode('secret'), $config->get('admin_password'));

    // Choosing no authentication forgets the credentials.
    $this->submitForm(['select-auth-method' => '-1'], 'Save Configuration');
    $config = $this->config('triplestore_indexer.settings');
    $this->assertSame('-1', $config->get('method_of_auth'));
    $this->assertNull($config->get('admin_username'));
    $this->assertNull($config->get('admin_password'));
    $this->assertNull($config->get('jwt_token'));
  }

  /**
   * A server error is shown, with the server's answer as text.
   */
  public function testServerError(): void {
    $this->scriptResponses([
      'triplestore.test' => [
        'status' => 500,
        'body' => '<script>alert("triplestore")</script>',
      ],
    ]);
    $this->submitSettings();

    $this->assertSession()->pageTextContains('Your Server URL is not valid, please check it again.');
    $this->assertSession()->pageTextContains('500 Internal Server Error');
    $this->assertSession()->responseNotContains('<script>alert("triplestore")</script>');
    $this->assertSession()->pageTextContains('<script>alert("triplestore")</script>');
    $this->assertNull($this->config('triplestore_indexer.settings')->get('server_url'));

    $this->scriptResponses(['triplestore.test' => ['status' => 204]]);
    $this->submitSettings();
    $this->assertSession()->pageTextContains('Your Server URL is not valid, please check it again.');
    $this->assertNull($this->config('triplestore_indexer.settings')->get('server_url'));
  }

  /**
   * A connection error fails, an unverified certificate only warns.
   */
  public function testConnectionErrors(): void {
    $this->scriptResponses([
      'triplestore.test' => [
        'errno' => 7,
        'message' => 'cURL error 7: Failed to connect to triplestore.test',
      ],
    ]);
    $this->submitSettings();
    $this->assertSession()->pageTextContains('Your Server URL is not valid, please check it again. Error message: cURL error 7: Failed to connect to triplestore.test');
    $this->assertNull($this->config('triplestore_indexer.settings')->get('server_url'));

    $this->scriptResponses([
      'triplestore.test' => [
        'errno' => 60,
        'message' => 'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
      ],
    ]);
    $this->submitSettings();
    $this->assertSession()->pageTextContains('SSL certificate could not be verified.');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame(self::SERVER, $this->config('triplestore_indexer.settings')->get('server_url'));
  }

  /**
   * A queue deleted while the form is open is refused.
   */
  public function testDeletedQueue(): void {
    $this->scriptResponses(['triplestore.test' => ['status' => 200]]);
    Queue::create([
      'id' => 'triplestore',
      'label' => 'Triplestore',
      'backend' => 'database',
      'backend_configuration' => ['lease_time' => 300],
      'processor' => 'cron',
      'processing_time' => 90,
    ])->save();
    $this->drupalGet(self::PATH);
    Queue::load('triplestore')->delete();

    $this->submitForm([
      'server_url' => self::SERVER,
      'namespace' => 'kb',
      'advancedqueue_id' => 'triplestore',
    ], 'Save Configuration');

    // Form API reports the vanished option first and keeps one error per
    // element.
    $this->assertSession()->pageTextContains('The submitted value triplestore in the Select a queue: element is not allowed.');
    $this->assertNull($this->config('triplestore_indexer.settings')->get('advancedqueue_id'));
  }

  /**
   * JWT authentication without the JWT module is refused with a message.
   */
  public function testJwtWithoutJwtModule(): void {
    $this->scriptResponses(['triplestore.test' => ['status' => 200]]);
    $this->submitSettings(['select-auth-method' => 'jwt']);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('JWT service is not available. Please ensure you have enabled the JWT module and configured the key.');
    $this->assertNull($this->config('triplestore_indexer.settings')->get('method_of_auth'));

    // As after choosing JWT in the select list.
    $this->configureIndexer(['method_of_auth' => 'jwt']);
    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('JWT service is not available.');
    $this->assertSession()->linkExists('Click here');
  }

}
