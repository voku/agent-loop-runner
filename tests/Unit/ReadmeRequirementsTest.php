<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ReadmeRequirementsTest extends TestCase
{
    public function testReadmeStatesTheAgentLoopConstraintThatComposerRequires(): void
    {
        $root = dirname(__DIR__, 2);

        $composerJson = file_get_contents($root . '/composer.json');
        self::assertIsString($composerJson, 'composer.json must be readable.');
        $composer = json_decode($composerJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $require = $composer['require'] ?? null;
        self::assertIsArray($require, 'composer.json must declare a require section.');
        $constraint = $require['voku/agent-loop'] ?? null;
        self::assertIsString($constraint, 'composer.json must require voku/agent-loop.');

        $readme = file_get_contents($root . '/README.md');
        self::assertIsString($readme, 'README.md must be readable.');

        $matched = preg_match_all(
            '/^\|\s*`voku\/agent-loop`\s*\|\s*`([^`]*)`\s*\|\s*$/m',
            $readme,
            $matches,
        );
        self::assertSame(1, $matched, 'README.md must contain exactly one Requirements row for `voku/agent-loop`.');

        self::assertSame(
            $constraint,
            $matches[1][0],
            'README.md Requirements row for voku/agent-loop must match composer.json require.voku/agent-loop.',
        );
    }
}
