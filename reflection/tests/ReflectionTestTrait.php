<?php

declare(strict_types=1);

namespace kuiper\reflection;

/**
 * Reflection 测试辅助 Trait
 *
 * 提供测试反射类时常用的辅助方法
 */
trait ReflectionTestTrait
{
    /**
     * 调用私有方法
     *
     * @param object $object 对象实例
     * @param string $methodName 方法名
     * @param mixed ...$args 方法参数
     * @return mixed 方法返回值
     */
    protected function invokePrivateMethod(object $object, string $methodName, mixed ...$args): mixed
    {
        $method = new \ReflectionMethod($object, $methodName);
        $method->setAccessible(true);

        return $method->invoke($object, ...$args);
    }

    /**
     * 获取私有属性值
     *
     * @param object $object 对象实例
     * @param string $propertyName 属性名
     * @return mixed 属性值
     */
    protected function getPrivateProperty(object $object, string $propertyName): mixed
    {
        $property = new \ReflectionProperty($object, $propertyName);
        $property->setAccessible(true);

        return $property->getValue($object);
    }

    /**
     * 设置私有属性值
     *
     * @param object $object 对象实例
     * @param string $propertyName 属性名
     * @param mixed $value 属性值
     */
    protected function setPrivateProperty(object $object, string $propertyName, mixed $value): void
    {
        $property = new \ReflectionProperty($object, $propertyName);
        $property->setAccessible(true);
        $property->setValue($object, $value);
    }

    /**
     * 创建临时目录
     *
     * @return string 临时目录路径
     */
    protected function createTempDirectory(): string
    {
        $dir = sys_get_temp_dir().'/test_reflection_'.uniqid('', true);
        mkdir($dir, 0777, true);

        return $dir;
    }

    /**
     * 删除目录及其内容
     *
     * @param string $dir 目录路径
     */
    protected function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }

    /**
     * 创建测试类文件
     *
     * @param string $dir 目录路径
     * @param string $className 类名
     * @param string $content 文件内容
     * @return string 文件完整路径
     */
    protected function createTestClassFile(string $dir, string $className, string $content): string
    {
        $fileName = $dir.'/'.$className.'.php';
        file_put_contents($fileName, $content);

        return $fileName;
    }

    /**
     * 创建测试用的 PHP 文件并返回内容
     *
     * @param string $className 类名
     * @param string $namespace 命名空间
     * @param array $properties 属性列表 ['propertyName' => 'type']
     * @param array $methods 方法列表 ['methodName' => 'signature']
     * @return string PHP 文件内容
     */
    protected function generateTestClassFile(
        string $className,
        string $namespace = 'TestFixtures',
        array $properties = [],
        array $methods = []
    ): string {
        $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nclass {$className}\n{\n";

        // 添加属性
        foreach ($properties as $name => $type) {
            $code .= "    private {$type} \${$name};\n\n";
        }

        // 添加方法
        foreach ($methods as $name => $returnType) {
            $code .= "    public function {$name}(): {$returnType}\n";
            $code .= "    {\n";
            $code .= "        // TODO: Implement\n";
            $code .= "    }\n\n";
        }

        $code .= "}\n";

        return $code;
    }

    /**
     * 清理静态缓存
     *
     * 用于测试后清理静态属性，避免测试间相互干扰
     *
     * @param class-string $className 类名
     * @param string $propertyName 属性名
     */
    protected function clearStaticProperty(string $className, string $propertyName): void
    {
        $property = new \ReflectionProperty($className, $propertyName);
        $property->setAccessible(true);
        $property->setValue(null, []);
    }
}
