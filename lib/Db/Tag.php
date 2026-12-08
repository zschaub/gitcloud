<?php

declare(strict_types=1);

namespace OCA\GitCloud\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * A named snapshot: a user-given label on one commit, backed by an annotated git tag
 * named $tagName.
 *
 * @method void setUserId(string $userId)
 * @method string getUserId()
 * @method void setCommitHash(string $commitHash)
 * @method string getCommitHash()
 * @method void setLabel(string $label)
 * @method string getLabel()
 * @method void setTagName(string $tagName)
 * @method string getTagName()
 * @method void setCreatedAt(int $createdAt)
 * @method int getCreatedAt()
 */
class Tag extends Entity {
	protected string $userId = '';
	protected string $commitHash = '';
	protected string $label = '';
	protected string $tagName = '';
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('userId', Types::STRING);
		$this->addType('commitHash', Types::STRING);
		$this->addType('label', Types::STRING);
		$this->addType('tagName', Types::STRING);
		$this->addType('createdAt', Types::INTEGER);
	}
}
