<?php

declare(strict_types=1);

return [
    'title' => 'Overridden Blog',
    'expect_isolated' => (bool) env('DOGFOOD_EXPECT_ISOLATED_BLOG', false),
];
