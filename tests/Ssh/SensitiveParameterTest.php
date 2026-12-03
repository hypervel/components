<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Ssh\Auth\PasswordCredential;
use Hypervel\Ssh\Command\CommandBuilder;
use Hypervel\Ssh\Command\CommandString;
use Hypervel\Ssh\Command\ScriptBuilder;
use Hypervel\Ssh\Command\SudoBuilder;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\FanOut\PendingPool;
use Hypervel\Ssh\Keys\PrivateKey;
use Hypervel\Ssh\Keys\SshKey;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\Testing\FakeConnection;
use Hypervel\Tests\TestCase;
use ReflectionMethod;
use SensitiveParameter;

class SensitiveParameterTest extends TestCase
{
    /**
     * Assert every package-owned secret entry point redacts its trace argument.
     */
    public function testSecretEntryPointsMarkEverySensitiveParameter(): void
    {
        $sensitiveParameters = [
            PendingConnection::class => [
                'usingKey' => ['privateKey', 'passphrase'],
                'usingPassword' => ['password'],
                'run' => ['input', 'sudoPassword'],
                'upload' => ['sudoPassword'],
            ],
            PendingPool::class => [
                'usingKey' => ['privateKey', 'passphrase'],
                'usingPassword' => ['password'],
            ],
            Session::class => [
                'run' => ['input', 'sudoPassword'],
                'sudo' => ['password'],
                'script' => ['contents'],
                'upload' => ['sudoPassword'],
            ],
            Connection::class => [
                'run' => ['input'],
                'upload' => ['sudoPassword'],
                'uploadWithSudo' => ['sudoPassword'],
                'sudoInstallCommand' => ['sudoPassword'],
                'runCommand' => ['input'],
                'writeCommandInput' => ['input'],
            ],
            FakeConnection::class => [
                'run' => ['input'],
                'upload' => ['sudoPassword'],
            ],
            CommandString::class => [
                'withSudo' => ['password'],
                'sudoInput' => ['password', 'input'],
            ],
            CommandBuilder::class => [
                'sudo' => ['password'],
            ],
            SudoBuilder::class => [
                '__construct' => ['password'],
                'run' => ['input'],
            ],
            ScriptBuilder::class => [
                '__construct' => ['contents'],
            ],
            PrivateKey::class => [
                '__construct' => ['key'],
                'fromString' => ['key', 'passphrase'],
                'toOpenSsh' => ['passphrase'],
                'toPkcs8' => ['passphrase'],
            ],
            SshKey::class => [
                'fromString' => ['key', 'passphrase'],
            ],
            PasswordCredential::class => [
                '__construct' => ['password'],
            ],
            Sftp::class => [
                'put' => ['contents'],
            ],
        ];

        foreach ($sensitiveParameters as $class => $methods) {
            foreach ($methods as $method => $parameterNames) {
                $parameters = [];

                foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
                    $parameters[$parameter->getName()] = $parameter;
                }

                foreach ($parameterNames as $parameterName) {
                    $this->assertNotEmpty(
                        $parameters[$parameterName]->getAttributes(SensitiveParameter::class),
                        "{$class}::{$method}(\${$parameterName}) must be marked sensitive.",
                    );
                }
            }
        }
    }
}
