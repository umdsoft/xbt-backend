<?php

declare(strict_types=1);

namespace Tests\Unit\It;

use App\Domains\It\Models\Section;
use PHPUnit\Framework\TestCase;

/** The scenes the IT portal renders (apps/web SceneKind, scripts/lib/content-schema.ts SCENES). */
final class SectionScenesTest extends TestCase
{
    public function test_portrait_replaced_the_ecosystem_constellation(): void
    {
        $this->assertSame(['hero', 'algorithm', 'globe', 'portrait', 'heritage-object'], Section::SCENES);
    }

    public function test_scene_problem_accepts_known_scenes_only(): void
    {
        foreach (Section::SCENES as $scene) {
            $this->assertNull(Section::sceneProblem(['scene' => $scene]), $scene);
        }

        $this->assertStringContainsString('portrait', (string) Section::sceneProblem(['scene' => 'ecosystem']));
        $this->assertNotNull(Section::sceneProblem([]));
        $this->assertNotNull(Section::sceneProblem(['scene' => ['portrait']]));
        $this->assertNotNull(Section::sceneProblem(['scene' => 'Portrait']));
    }
}
