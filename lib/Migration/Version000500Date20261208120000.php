<?php

declare(strict_types=1);

namespace OCA\GitCloud\Migration;

use Closure;
use OCA\GitCloud\Db\TagMapper;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds `gitcloud_tags`: one row per named snapshot. A label names a whole commit
 * (every file's snapshot recorded with that commit hash shows it), and is backed by an
 * annotated git tag whose ref name is stored as `tag_name`.
 */
class Version000500Date20261208120000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable(TagMapper::TABLE_NAME)) {
			$table = $schema->createTable(TagMapper::TABLE_NAME);
			$table->addColumn('id', 'bigint', [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('user_id', 'string', [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('commit_hash', 'string', [
				'notnull' => true,
				'length' => 64,
			]);
			$table->addColumn('label', 'string', [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('tag_name', 'string', [
				'notnull' => true,
				'length' => 255,
			]);
			$table->addColumn('created_at', 'bigint', [
				'notnull' => true,
				'length' => 20,
			]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'commit_hash'], 'gitcloud_tag_commit_uniq');
			$table->addUniqueIndex(['user_id', 'tag_name'], 'gitcloud_tag_name_uniq');
		}

		return $schema;
	}
}
