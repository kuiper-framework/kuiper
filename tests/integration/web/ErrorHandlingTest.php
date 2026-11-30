<?php

declare(strict_types=1);

namespace kuiper\integration\web;

use kuiper\integration\web\fixtures\BadRequestException;
use kuiper\integration\web\fixtures\ErrorHandlerFormController;
use kuiper\integration\web\fixtures\ErrorHandlerUserController;
use kuiper\integration\web\fixtures\NotFoundException;
use kuiper\integration\web\fixtures\UserNotFoundException;
use kuiper\integration\web\fixtures\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Web 错误处理模块文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class ErrorHandlingTest extends TestCase
{
    /**
     * 测试文档中的 ValidationException 自定义异常类.
     */
    public function testValidationException(): void
    {
        $errors = [
            'name' => 'Name is required',
            'email' => 'Email is invalid',
        ];

        $exception = new ValidationException($errors);

        $this->assertInstanceOf(\InvalidArgumentException::class, $exception);
        $this->assertEquals('Validation failed', $exception->getMessage());
        $this->assertEquals($errors, $exception->getErrors());
    }

    /**
     * 测试文档中的 NotFoundException 自定义异常类.
     */
    public function testNotFoundException(): void
    {
        $exception = new NotFoundException('Resource not found');

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertEquals('Resource not found', $exception->getMessage());
    }

    /**
     * 测试文档中的 UserNotFoundException 自定义 HTTP 异常类.
     */
    public function testUserNotFoundException(): void
    {
        $userId = 123;
        $exception = new UserNotFoundException($userId);

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertEquals('User with ID 123 not found', $exception->getMessage());
        $this->assertEquals(404, $exception->getCode());
    }

    /**
     * 测试文档中的 BadRequestException 自定义异常类.
     */
    public function testBadRequestException(): void
    {
        $exception = new BadRequestException('Bad request data');

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertEquals('Bad request data', $exception->getMessage());
    }

    /**
     * 测试文档中的 ErrorHandlerUserController 类存在且可实例化.
     */
    public function testErrorHandlerUserControllerExists(): void
    {
        $controller = new ErrorHandlerUserController();

        $this->assertInstanceOf(ErrorHandlerUserController::class, $controller);
    }

    /**
     * 测试文档中的 ErrorHandlerUserController 处理验证异常的方法.
     */
    public function testErrorHandlerUserControllerOnValidationException(): void
    {
        $controller = new ErrorHandlerUserController();
        $errors = ['field' => 'Field is required'];
        $exception = new ValidationException($errors);

        $result = $controller->onValidationException($exception);

        $this->assertIsArray($result);
        $this->assertEquals('Validation failed', $result['error']);
        $this->assertEquals($errors, $result['messages']);
    }

    /**
     * 测试文档中的 ErrorHandlerUserController 处理未找到异常的方法.
     */
    public function testErrorHandlerUserControllerOnNotFoundException(): void
    {
        $controller = new ErrorHandlerUserController();
        $exception = new NotFoundException('User not found');

        $result = $controller->onNotFoundException($exception);

        $this->assertIsArray($result);
        $this->assertEquals('User not found', $result['error']);
    }

    /**
     * 测试文档中的 ErrorHandlerUserController show 方法正常返回.
     */
    public function testErrorHandlerUserControllerShow(): void
    {
        $controller = new ErrorHandlerUserController();

        $result = $controller->show(1);

        $this->assertIsArray($result);
        $this->assertEquals(1, $result['id']);
        $this->assertEquals('Test User', $result['name']);
    }

    /**
     * 测试文档中的 ErrorHandlerUserController show 方法抛出异常.
     */
    public function testErrorHandlerUserControllerShowThrowsException(): void
    {
        $controller = new ErrorHandlerUserController();

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('User not found');

        $controller->show(0);
    }

    /**
     * 测试文档中的 ErrorHandlerFormController 类存在且可实例化.
     */
    public function testErrorHandlerFormControllerExists(): void
    {
        $controller = new ErrorHandlerFormController();

        $this->assertInstanceOf(ErrorHandlerFormController::class, $controller);
    }

    /**
     * 测试文档中的 ErrorHandlerFormController 处理 ValidationException.
     */
    public function testErrorHandlerFormControllerOnValidationException(): void
    {
        $controller = new ErrorHandlerFormController();
        $errors = ['field' => 'Field is required'];
        $exception = new ValidationException($errors);

        $result = $controller->onException($exception);

        $this->assertIsArray($result);
        $this->assertEquals('validation', $result['error']);
        $this->assertEquals($errors, $result['messages']);
    }

    /**
     * 测试文档中的 ErrorHandlerFormController 处理 BadRequestException.
     */
    public function testErrorHandlerFormControllerOnBadRequestException(): void
    {
        $controller = new ErrorHandlerFormController();
        $exception = new BadRequestException('Invalid request');

        $result = $controller->onException($exception);

        $this->assertIsArray($result);
        $this->assertEquals('bad_request', $result['error']);
        $this->assertEquals('Invalid request', $result['message']);
    }

    /**
     * 测试文档中的错误响应格式 - 数组返回.
     */
    public function testErrorResponseFormat(): void
    {
        // 模拟 API 控制器返回的错误响应格式
        $errorResponse = [
            'success' => false,
            'error' => [
                'type' => ValidationException::class,
                'message' => 'Validation failed',
            ],
        ];

        $this->assertIsArray($errorResponse);
        $this->assertFalse($errorResponse['success']);
        $this->assertEquals(ValidationException::class, $errorResponse['error']['type']);
        $this->assertEquals('Validation failed', $errorResponse['error']['message']);
    }

    /**
     * 测试 HTTP 状态码映射.
     */
    public function testHttpStatusCodes(): void
    {
        // 测试各种异常的 HTTP 状态码
        $notFoundException = new UserNotFoundException(123);
        $this->assertEquals(404, $notFoundException->getCode());

        $validationException = new ValidationException([]);
        // ValidationException 继承 InvalidArgumentException，默认 code 为 0
        $this->assertEquals(0, $validationException->getCode());

        $badRequestException = new BadRequestException('Bad request');
        $this->assertEquals(0, $badRequestException->getCode());
    }

    /**
     * 测试语义化异常的最佳实践.
     */
    public function testSemanticExceptions(): void
    {
        // ✅ 好的做法：使用有意义的异常类
        $userNotFound = new UserNotFoundException(123);
        $this->assertStringContainsString('User with ID 123', $userNotFound->getMessage());

        // 验证异常类型可以被正确识别
        $this->assertInstanceOf(\RuntimeException::class, $userNotFound);
    }

    /**
     * 测试提供有用错误信息的最佳实践.
     */
    public function testUsefulErrorMessages(): void
    {
        $userId = 456;
        $exception = new UserNotFoundException($userId);

        // ✅ 好的做法：包含上下文信息
        $this->assertStringContainsString("{$userId}", $exception->getMessage());
        $this->assertStringContainsString('not found', $exception->getMessage());
    }

    /**
     * 测试错误日志上下文信息构建.
     */
    public function testErrorLogContext(): void
    {
        $exception = new \Exception('Test exception', 500);

        // 模拟构建错误日志上下文
        $context = [
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'trace' => $exception->getTraceAsString(),
        ];

        $this->assertEquals(\Exception::class, $context['exception']);
        $this->assertEquals('Test exception', $context['message']);
        $this->assertNotEmpty($context['file']);
        $this->assertNotEmpty($context['line']);
        $this->assertNotEmpty($context['trace']);
    }
}
