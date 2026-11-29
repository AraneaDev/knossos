<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery;

use Knossos\Discovery\IgnoreMatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Claude Code parks its worktrees under `.claude/worktrees`, usually excluded
 * only through `.git/info/exclude`, which the walk does not read. Walking them
 * scanned every parked checkout's dependencies, and aborted whenever another
 * session edited one mid-scan. The rest of `.claude`, and a `worktrees`
 * folder anywhere else, is still the project's.
 */
#[Group('ignore-matcher')]
final class IgnoreMatcherClaudeWorktreesTest extends TestCase
{
    public function testMatchesPathInsideClaudeCodeWorktrees(): void
    {
        $matcher = new IgnoreMatcher([]);

        assertSame(true, $matcher->matches('.claude/worktrees/fix-x/coverage/js/app.js'));
        assertSame(true, $matcher->matches('.claude/worktrees/fix-x/src/Thing.php'));
    }

    public function testLeavesTheRestOfClaudeAndOtherWorktreesFoldersAlone(): void
    {
        $matcher = new IgnoreMatcher([]);

        assertSame(false, $matcher->matches('.claude/skills/x/SKILL.md'));
        assertSame(false, $matcher->matches('src/worktrees/Manager.php'));
        assertSame(false, $matcher->matches('worktrees/notes.md'));
    }
}
