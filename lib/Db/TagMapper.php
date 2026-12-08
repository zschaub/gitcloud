<?php

declare(strict_types=1);

namespace OCA\GitCloud\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * Every lookup is scoped by user, like SnapshotMapper's.
 *
 * @template-extends QBMapper<Tag>
 */
class TagMapper extends QBMapper {
	public const TABLE_NAME = 'gitcloud_tags';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE_NAME, Tag::class);
	}

	public function findForCommit(string $userId, string $commitHash): ?Tag {
		$qb = $this->db->getQueryBuilder();

		$select = $qb
			->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('commit_hash', $qb->createNamedParameter($commitHash)));

		try {
			return $this->findEntity($select);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByTagName(string $userId, string $tagName): ?Tag {
		$qb = $this->db->getQueryBuilder();

		$select = $qb
			->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('tag_name', $qb->createNamedParameter($tagName)));

		try {
			return $this->findEntity($select);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @return array<string, Tag> Every tag of the user, keyed by commit hash.
	 */
	public function findAllForUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();

		$select = $qb
			->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		$tags = [];
		foreach ($this->findEntities($select) as $tag) {
			$tags[$tag->getCommitHash()] = $tag;
		}

		return $tags;
	}

	/**
	 * Deletes every tag row of the user, used when their whole history is wiped.
	 */
	public function deleteAllForUser(string $userId): void {
		$qb = $this->db->getQueryBuilder();

		$qb
			->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		$qb->executeStatement();
	}
}
