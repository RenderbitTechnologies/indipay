<?php

namespace Softon\Indipay\Tests;

use PHPUnit\Framework\TestCase;

class ComposerConstraintsTest extends TestCase
{
    private function require_()
    {
        $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

        return $composer['require'];
    }

    public function test_guzzle_constraint_excludes_guzzle_5()
    {
        // Guzzle 6 and 7 before 7.15.2 have known security advisories (the newest fixed in 7.15.2); Guzzle 8.0.0 has two, fixed in 8.0.1.
        $this->assertSame('^7.15.2|^8.7', $this->require_()['guzzlehttp/guzzle']);
    }

    public function test_php_constraint_has_real_floor_and_upper_bound()
    {
        // Guzzle 7.15.2, the lowest version without known advisories, needs PHP 7.2.5.
        $this->assertSame('^7.2.5|^8.0', $this->require_()['php']);
    }
}
