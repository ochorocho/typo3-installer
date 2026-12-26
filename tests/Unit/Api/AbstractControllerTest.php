<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use TYPO3\Installer\Api\AbstractController;

/**
 * Test case for AbstractController
 */
class AbstractControllerTest extends TestCase
{
    private AbstractController $controller;

    protected function setUp(): void
    {
        // Create a concrete implementation for testing
        $this->controller = new class extends AbstractController {
            public function testParseJsonBody(Request $request): array|JsonResponse
            {
                return $this->parseJsonBody($request);
            }

            public function testSuccessResponse(array $data = []): JsonResponse
            {
                return $this->successResponse($data);
            }

            public function testErrorResponse(string $message, int $statusCode = 400): JsonResponse
            {
                return $this->errorResponse($message, $statusCode);
            }
        };
    }

    public function testParseJsonBodyWithValidJson(): void
    {
        $request = Request::create('/test', 'POST', [], [], [], [], '{"foo":"bar","baz":123}');

        /** @var array<string, mixed> $result */
        $result = $this->controller->testParseJsonBody($request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('foo', $result);
        $this->assertArrayHasKey('baz', $result);
        $this->assertSame('bar', $result['foo']);
        $this->assertSame(123, $result['baz']);
    }

    public function testParseJsonBodyWithEmptyContent(): void
    {
        $request = Request::create('/test', 'POST', [], [], [], [], '');

        /** @var array<string, mixed> $result */
        $result = $this->controller->testParseJsonBody($request);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testParseJsonBodyWithInvalidJson(): void
    {
        $request = Request::create('/test', 'POST', [], [], [], [], 'invalid json');

        $result = $this->controller->testParseJsonBody($request);

        $this->assertInstanceOf(JsonResponse::class, $result);
        $this->assertSame(400, $result->getStatusCode());

        /** @var string $content */
        $content = $result->getContent();
        /** @var array{error: bool, message: string} $data */
        $data = json_decode($content, true);
        $this->assertTrue($data['error']);
        $this->assertSame('Invalid request data', $data['message']);
    }

    public function testSuccessResponseWithoutData(): void
    {
        $response = $this->controller->testSuccessResponse();

        $this->assertSame(200, $response->getStatusCode());

        /** @var string $content */
        $content = $response->getContent();
        /** @var array{success: bool} $data */
        $data = json_decode($content, true);
        $this->assertTrue($data['success']);
    }

    public function testSuccessResponseWithData(): void
    {
        $response = $this->controller->testSuccessResponse(['message' => 'Test success', 'count' => 42]);

        $this->assertSame(200, $response->getStatusCode());

        /** @var string $content */
        $content = $response->getContent();
        /** @var array{success: bool, message: string, count: int} $data */
        $data = json_decode($content, true);
        $this->assertTrue($data['success']);
        $this->assertSame('Test success', $data['message']);
        $this->assertSame(42, $data['count']);
    }

    public function testErrorResponseWithDefaultStatus(): void
    {
        $response = $this->controller->testErrorResponse('Something went wrong');

        $this->assertSame(400, $response->getStatusCode());

        /** @var string $content */
        $content = $response->getContent();
        /** @var array{error: bool, message: string} $data */
        $data = json_decode($content, true);
        $this->assertTrue($data['error']);
        $this->assertSame('Something went wrong', $data['message']);
    }

    public function testErrorResponseWithCustomStatus(): void
    {
        $response = $this->controller->testErrorResponse('Not found', 404);

        $this->assertSame(404, $response->getStatusCode());

        /** @var string $content */
        $content = $response->getContent();
        /** @var array{error: bool, message: string} $data */
        $data = json_decode($content, true);
        $this->assertTrue($data['error']);
        $this->assertSame('Not found', $data['message']);
    }
}
