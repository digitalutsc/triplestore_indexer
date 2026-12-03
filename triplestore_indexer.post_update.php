<?php

/**
 * @file
 * Post update functions for Triplestore Indexer.
 */

/**
 * Remove the unused "triplestore_indexer" key from the module settings.
 */
function triplestore_indexer_post_update_settings_schema() {
  // Earlier versions installed the settings with an empty top-level
  // "triplestore_indexer" key that nothing reads and the config schema
  // doesn't describe. Saving also casts the other settings to their schema
  // types.
  $config = \Drupal::configFactory()->getEditable('triplestore_indexer.settings');
  if ($config->isNew()) {
    return;
  }
  $config->clear('triplestore_indexer')->save();
}
