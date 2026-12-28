<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use TYPO3\Installer\Api\DatabaseController;
use TYPO3\Installer\Service\DatabaseTester;

class DatabaseControllerTest extends TestCase
{
    #[Test]
    public function postgresqlWithoutPortIsTestedWithItsDefaultPort(): void
    {
        $tester = $this->createMock(DatabaseTester::class);
        $tester->expects(self::once())->method('testConnection')->with('pdo_pgsql', 'db', 5432, 'typo3', 'user', ' secret ');

        // The form sends null if the field is empty
        $body = '{"driver": "pdo_pgsql", "host": " db ", "port": null, "name": "typo3", "user": "user", "password": " secret "}';
        $response = (new DatabaseController($tester))->test(
            Request::create('/', 'POST', server: ['HTTP_ORIGIN' => 'http://localhost'], content: $body)
        );

        self::assertSame(200, $response->getStatusCode());
    }
}
