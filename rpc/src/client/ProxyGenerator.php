<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\rpc\client;

use kuiper\swoole\pool\GeneratedClass;
use Laminas\Code\Generator\ClassGenerator;
use Laminas\Code\Generator\MethodGenerator;
use Laminas\Code\Generator\ParameterGenerator;

class ProxyGenerator implements ProxyGeneratorInterface
{
    /**
     * @param class-string $interfaceName
     * @param array<mixed> $context
     */
    public function generate(string $interfaceName, array $context = []): GeneratedClass
    {
        $reflection = new \ReflectionClass($interfaceName);
        if (!$reflection->isInterface()) {
            throw new \InvalidArgumentException("{$interfaceName} must be an interface");
        }

        $proxyClassName = $this->generateProxyClassName($interfaceName);
        $generator = new ClassGenerator();
        $generator->setName($proxyClassName);
        $generator->setImplementedInterfaces([$interfaceName]);

        $generator->addPropertyFromGenerator(
            new \Laminas\Code\Generator\PropertyGenerator('rpcExecutorFactory', null, \Laminas\Code\Generator\PropertyGenerator::FLAG_PRIVATE)
        );
        $constructor = new MethodGenerator('__construct');
        $constructor->setParameter(new ParameterGenerator('rpcExecutorFactory', RpcExecutorFactoryInterface::class));
        $constructor->setBody('$this->rpcExecutorFactory = $rpcExecutorFactory;');
        $generator->addMethodFromGenerator($constructor);

        foreach ($reflection->getMethods() as $method) {
            if ($method->isConstructor() || $method->isDestructor()) {
                continue;
            }

            $methodGenerator = $this->generateMethod($method);
            $generator->addMethodFromGenerator($methodGenerator);
        }

        $code = "<?php\n\ndeclare(strict_types=1);\n\n"
            .$generator->generate();

        return new GeneratedClass($proxyClassName, $code);
    }

    private function generateMethod(\ReflectionMethod $method): MethodGenerator
    {
        $methodGenerator = new MethodGenerator($method->getName());

        foreach ($method->getParameters() as $param) {
            $paramType = $param->getType();
            $paramGenerator = new ParameterGenerator(
                name: $param->getName(),
                // 必须用完整类型串（含 "?"），否则可空参数会被生成成非可空类型，eval 时 Fatal
                type: $this->renderType($paramType),
                defaultValue: $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null,
                passByReference: $param->isPassedByReference(),
            );
            $methodGenerator->setParameter($paramGenerator);
        }

        $returnType = $method->getReturnType();
        // 只有具名返回类型才能声明；联合/交叉类型不声明返回类型，但仍然要返回值
        $namedReturnType = $returnType instanceof \ReflectionNamedType ? $returnType : null;
        $isVoid = null !== $namedReturnType && 'void' === $namedReturnType->getName();

        $methodName = $method->getName();
        $outParamNames = [];
        foreach ($method->getParameters() as $param) {
            if ($param->isPassedByReference()) {
                $outParamNames[] = $param->getName();
            }
        }
        // out 参数不参与请求参数，由服务端回填
        $callArgs = $this->buildCallArguments($method);

        $call = "\$this->rpcExecutorFactory->createExecutor(\$this, '{$methodName}', [{$callArgs}])";

        if ([] !== $outParamNames) {
            // TARS 多输出参数：列表解构把 [返回值, ...out] 依次回填到引用参数
            $returnVariable = 'result';
            while (in_array($returnVariable, $outParamNames, true)) {
                $returnVariable .= '_';
            }
            $targets = array_merge([$returnVariable], $outParamNames);
            $body = '[$'.implode(', $', $targets).'] = '.$call.'->executeAll();';
            if ($isVoid) {
                $body .= "\n    unset(\$".$returnVariable.');';
            } else {
                $body .= "\n    return \$".$returnVariable.';';
            }
        } elseif ($isVoid) {
            $body = $call.'->execute();';
        } else {
            $body = '$result = '.$call."->execute();\n    return \$result;";
        }

        $methodGenerator->setBody($body);

        // 返回类型同样要保留 "?"，否则可空返回值会被声明成非可空
        $returnTypeString = $this->renderType($returnType);
        if (null !== $returnTypeString) {
            $methodGenerator->setReturnType($returnTypeString);
        }

        return $methodGenerator;
    }

    /**
     * 把反射类型渲染成类型声明串（保留 "?" 可空标记）；联合/交叉类型不做声明.
     */
    private function renderType(?\ReflectionType $type): ?string
    {
        if (!$type instanceof \ReflectionNamedType) {
            return null;
        }
        $name = $type->getName();
        $isNullable = $type->allowsNull() && !in_array($name, ['mixed', 'null'], true);

        return ($isNullable ? '?' : '').$name;
    }

    private function buildCallArguments(\ReflectionMethod $method): string
    {
        $parts = [];
        foreach ($method->getParameters() as $param) {
            // out 参数（引用参数）由服务端回填，不出现在请求参数里
            if ($param->isPassedByReference()) {
                continue;
            }
            $parts[] = "'".$param->getName()."' => \$".$param->getName();
        }

        return implode(', ', $parts);
    }

    private function generateProxyClassName(string $interfaceName): string
    {
        $parts = explode('\\', $interfaceName);
        $shortName = end($parts);

        return '\\kuiper\\rpc\\client\\generated\\'.$shortName.'Proxy';
    }
}
