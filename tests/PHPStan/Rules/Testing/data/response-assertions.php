<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing\Data;

use Hypervel\Foundation\Testing\TestCase;
use Hypervel\Http\Client\Response;
use Hypervel\Inertia\Testing\AssertableInertia;
use Hypervel\Mail\Mailable;
use Hypervel\Testing\Fluent\AssertableJson;
use Hypervel\Testing\TestResponse;
use Hypervel\Testing\TestView;

function checkResponse(TestResponse $response, TestView $view, Response $client): void
{
    $response->assertSessionHasAll(['status']);
    $response->assertViewHasAll(['user']);
    $view->assertViewHasAll(['user']);
    $response->collect('data');
    $client->collect('data');
}

function checkMail(Mailable $mail): void
{
    $mail->assertHasTo('user@example.org');
}

function checkRequests(TestCase $test): void
{
    $test->disableCookieEncryption();
    $test->followingRedirects();
}

function checkFluent(AssertableJson $json, AssertableInertia $page): void
{
    $json->hasAll(['status']);
    $page->missingAll(['error']);
    $json->whereAll(['id' => 1]);
    $json->whereAllType(['id' => 'integer']);
}
