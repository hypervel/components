<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Mcp\Skills;

use Hypervel\Mcp\Server\Skill;

class BlogSkill extends Skill
{
    public function path(): string
    {
        return 'skills/editorial-guide';
    }
}
