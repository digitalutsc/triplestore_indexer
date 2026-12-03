<?php

namespace Drupal\Tests\triplestore_indexer\Kernel;

use Drupal\Core\Form\FormState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Triplestore Index and Delete context reactions.
 *
 * @group triplestore_indexer
 */
#[RunTestsInSeparateProcesses]
class ReactionTest extends TriplestoreIndexerKernelTestBase {

  /**
   * Creates a reaction plugin.
   */
  protected function reaction(string $id, string $action = '') {
    return $this->container->get('plugin.manager.context_reaction')
      ->createInstance($id, ['actions' => $action]);
  }

  /**
   * The form offers the module's actions of the reaction's kind.
   */
  public function testConfigurationForm(): void {
    $form_state = new FormState();
    $reaction = $this->reaction('triplestore_index_reaction', 'index_media_to_triplestore_advancedqueue');
    $form = $reaction->buildConfigurationForm([], $form_state);
    $this->assertSame([
      'Node' => ['index_node_to_triplestore_advancedqueue'],
      'Media' => ['index_media_to_triplestore_advancedqueue'],
      'Taxonomy_term' => ['index_taxonomy_term_to_triplestore_advancedqueue'],
    ], array_map('array_keys', $form['actions']['#options']));
    $this->assertSame('index_media_to_triplestore_advancedqueue', $form['actions']['#default_value']);
    $this->assertSame('Pre-configure a triplestore index action.', (string) $reaction->summary());

    $reaction = $this->reaction('triplestore_delete_reaction');
    $form = $reaction->buildConfigurationForm([], $form_state);
    $this->assertSame([
      'Node' => ['delete_node_in_triplestore_advancedqueue'],
      'Media' => ['delete_media_in_triplestore_advancedqueue'],
      'Taxonomy_term' => ['delete_taxonomy_term_in_triplestore_advancedqueue'],
    ], array_map('array_keys', $form['actions']['#options']));
    $this->assertSame('Pre-configure a triplestore delete action.', (string) $reaction->summary());

    $form_state->setValue('actions', 'delete_node_in_triplestore_advancedqueue');
    $reaction->submitConfigurationForm($form, $form_state);
    $this->assertSame('delete_node_in_triplestore_advancedqueue', $reaction->getConfiguration()['actions']);
  }

  /**
   * A reaction runs its action only for entities of the action's type.
   */
  public function testExecuteMatchesEntityType(): void {
    $node = $this->createNode();
    $term = $this->createTerm();
    $media = $this->createMedia();
    $this->configureIndexer();

    $this->reaction('triplestore_index_reaction', 'index_node_to_triplestore_advancedqueue')->execute($term);
    $this->reaction('triplestore_index_reaction', 'index_node_to_triplestore_advancedqueue')->execute($media);
    $this->assertSame([], $this->queuedJobs());

    $this->reaction('triplestore_index_reaction', 'index_node_to_triplestore_advancedqueue')->execute($node);
    $this->reaction('triplestore_index_reaction', 'index_taxonomy_term_to_triplestore_advancedqueue')->execute($term);
    $this->reaction('triplestore_delete_reaction', 'delete_media_in_triplestore_advancedqueue')->execute($media);
    $this->assertSame([
      [$node->id(), 'node', 'insert'],
      [$term->id(), 'taxonomy_term', 'insert'],
      [$media->id(), 'media', 'delete'],
    ], array_map(fn($job) => [
      $job['payload']['nid'],
      $job['payload']['type'],
      $job['payload']['action'],
    ], $this->queuedJobs()));
  }

  /**
   * The actions check the user's access to the entity.
   */
  public function testActionAccess(): void {
    $node = $this->createNode();
    $term = $this->createTerm();
    $media = $this->createMedia();
    $storage = $this->container->get('entity_type.manager')->getStorage('action');
    $admin = $this->createUser([], NULL, TRUE);
    $nobody = $this->createUser();
    foreach ([
      'index_node_to_triplestore_advancedqueue' => $node,
      'delete_node_in_triplestore_advancedqueue' => $node,
      'index_taxonomy_term_to_triplestore_advancedqueue' => $term,
      'delete_taxonomy_term_in_triplestore_advancedqueue' => $term,
      'index_media_to_triplestore_advancedqueue' => $media,
      'delete_media_in_triplestore_advancedqueue' => $media,
    ] as $id => $entity) {
      $plugin = $storage->load($id)->getPlugin();
      $this->assertTrue($plugin->access($entity, $admin), $id);
      $this->assertFalse($plugin->access($entity, $nobody), $id);
    }
  }

}
