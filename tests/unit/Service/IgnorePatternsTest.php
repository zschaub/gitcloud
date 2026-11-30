<?php

declare(strict_types=1);

namespace Service;

use OCA\GitCloud\AppInfo\Application;
use OCA\GitCloud\Service\IgnorePatterns;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

final class IgnorePatternsTest extends TestCase {
	public function testNameOnlyPatternMatchesAtAnyDepth(): void {
		$this->assertTrue(IgnorePatterns::matches('a.tmp', false, ['*.tmp']));
		$this->assertTrue(IgnorePatterns::matches('docs/deep/a.tmp', false, ['*.tmp']));
		$this->assertTrue(IgnorePatterns::matches('/docs/.DS_Store', false, ['.DS_Store']));
		$this->assertFalse(IgnorePatterns::matches('docs/a.txt', false, ['*.tmp']));
		$this->assertFalse(IgnorePatterns::matches('docs/a.tmp.txt', false, ['*.tmp']));
	}

	public function testPatternWithSlashIsAnchoredAndStarDoesNotCrossSlash(): void {
		$this->assertTrue(IgnorePatterns::matches('build/out.log', false, ['build/*.log']));
		$this->assertTrue(IgnorePatterns::matches('build/out.log', false, ['/build/*.log']));
		$this->assertFalse(IgnorePatterns::matches('src/build/out.log', false, ['build/*.log']));
		$this->assertFalse(IgnorePatterns::matches('build/sub/out.log', false, ['build/*.log']));
		$this->assertTrue(IgnorePatterns::matches('/notes.md', false, ['/notes.md']));
		$this->assertFalse(IgnorePatterns::matches('docs/notes.md', false, ['/notes.md']));
	}

	public function testFolderPatternMatchesTheFolderAndEverythingUnderIt(): void {
		$this->assertTrue(IgnorePatterns::matches('project/node_modules', true, ['node_modules/']));
		$this->assertTrue(IgnorePatterns::matches('project/node_modules/pkg/index.js', false, ['node_modules/']));
		// A folder-only pattern never matches a file of the same name.
		$this->assertFalse(IgnorePatterns::matches('project/node_modules', false, ['node_modules/']));
		// A file under an anchored folder pattern is matched too.
		$this->assertTrue(IgnorePatterns::matches('cache/x/y.bin', false, ['/cache/']));
		$this->assertFalse(IgnorePatterns::matches('docs/cache/y.bin', false, ['/cache/']));
	}

	public function testNormalizeDropsCommentsAndBlanksTrimsAndDeduplicates(): void {
		$this->assertSame(
			['*.tmp', '.DS_Store', '\\#literal'],
			IgnorePatterns::normalize(['  *.tmp  ', '', '# a comment', '   ', '.DS_Store', '*.tmp', '\\#literal', 42, null]),
		);
	}

	public function testEscapedBracketMatchesLiteralBracket(): void {
		$this->assertTrue(IgnorePatterns::matches('docs/[draft].md', false, ['\\[draft\\].md']));
		$this->assertFalse(IgnorePatterns::matches('docs/d.md', false, ['\\[draft\\].md']));
		// Unescaped, it is a character class.
		$this->assertTrue(IgnorePatterns::matches('docs/d.md', false, ['[draft].md']));
	}

	public function testOfficeAndLibreOfficeLockFilesMatchTheDefaults(): void {
		$defaults = IgnorePatterns::DEFAULT_PATTERNS;
		$this->assertTrue(IgnorePatterns::matches('Reports/~$budget.xlsx', false, $defaults));
		$this->assertTrue(IgnorePatterns::matches('Reports/.~lock.budget.ods#', false, $defaults));
		$this->assertTrue(IgnorePatterns::matches('Reports/upload.part', false, $defaults));
		$this->assertTrue(IgnorePatterns::matches('Thumbs.db', false, $defaults));
		$this->assertFalse(IgnorePatterns::matches('Reports/budget.xlsx', false, $defaults));
		$this->assertFalse(IgnorePatterns::matches('Reports/budget.ods', false, $defaults));
	}

	public function testNoPatternsMatchNothing(): void {
		$this->assertFalse(IgnorePatterns::matches('a.tmp', false, []));
	}

	public function testValidateEnforcesCountAndLengthLimits(): void {
		$this->assertNull(IgnorePatterns::validate(IgnorePatterns::DEFAULT_PATTERNS));
		$this->assertNull(IgnorePatterns::validate([]));

		$tooMany = array_map(static fn (int $i): string => "*.ext$i", range(1, IgnorePatterns::MAX_PATTERNS + 1));
		$this->assertStringContainsString('Too many', (string)IgnorePatterns::validate($tooMany));

		$this->assertNull(IgnorePatterns::validate([str_repeat('a', IgnorePatterns::MAX_PATTERN_LENGTH)]));
		$this->assertStringContainsString('too long', (string)IgnorePatterns::validate([str_repeat('a', IgnorePatterns::MAX_PATTERN_LENGTH + 1)]));
	}

	public function testAdminPatternsAsksForTheDefaultsAsTheFallback(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())
			->method('getValueArray')
			->with(Application::APP_ID, IgnorePatterns::CONFIG_KEY, IgnorePatterns::DEFAULT_PATTERNS)
			->willReturnArgument(2);

		$this->assertSame(IgnorePatterns::DEFAULT_PATTERNS, IgnorePatterns::adminPatterns($appConfig));
	}

	public function testAdminPatternsSavedAsEmptyStayEmpty(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueArray')->willReturn([]);

		$this->assertSame([], IgnorePatterns::adminPatterns($appConfig));
	}

	public function testUserPatternsReadsThePerUserKey(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())
			->method('getValueArray')
			->with('alice', Application::APP_ID, IgnorePatterns::CONFIG_KEY, [])
			->willReturn([' *.bak ', '# note']);

		$this->assertSame(['*.bak'], IgnorePatterns::userPatterns($userConfig, 'alice'));
	}
}
