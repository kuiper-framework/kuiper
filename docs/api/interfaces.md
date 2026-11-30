# 接口参考

> 本文档由脚本自动生成，请勿手动编辑

本文档列出了 Kuiper 框架中的公共接口。

## ContainerBuilderInterface

**命名空间**: `kuiper\di`

**这是一个接口**

### 方法

#### addBeanAwareInjection()

```php
self addBeanAwareInjection(kuiper\di\BeanAwareInjection $injection)
```

#### hasDefinition()

```php
bool hasDefinition(string $name)
```

* 是否已经注册了指定名称的 Bean 定义.

#### build()

```php
Psr\Container\ContainerInterface build()
```

## DefinitionConfiguration

**命名空间**: `kuiper\di`

**这是一个接口**

### 方法

#### getDefinitions()

```php
array getDefinitions()
```

* Creates php-di definitions. * * @return array&lt;mixed&gt; * @return array&lt;mixed&gt;

## ControllerInterface

**命名空间**: `kuiper\web\controller`

**这是一个接口**

### 方法

#### initialize()

```php
initialize()
```

* Initialize controller. * if return ResponseInterface, stop execute action and return the response. * * @return ResponseInterface|void|null

#### withRequest()

```php
static withRequest(Psr\Http\Message\ServerRequestInterface $request)
```

* Sets request. * * @param ServerRequestInterface $request * * @return static

#### withResponse()

```php
static withResponse(Psr\Http\Message\ResponseInterface $response)
```

* Sets response. * * @param ResponseInterface $response * * @return static

#### getResponse()

```php
Psr\Http\Message\ResponseInterface getResponse()
```

* Gets the response.

## TransporterInterface

**命名空间**: `kuiper\rpc\transporter`

**这是一个接口**

### 方法

#### send()

```php
kuiper\rpc\transporter\message\TransportResponseInterface send(kuiper\rpc\transporter\message\TransportRequestInterface $request)
```

#### sendDirect()

```php
kuiper\rpc\transporter\message\TransportResponseInterface sendDirect(mixed $connection, kuiper\rpc\transporter\message\TransportRequestInterface $request)
```

* Send request using an already-established connection. * * @param mixed $connection the connection taken from pool * @param TransportRequestInterface $request * * @return TransportResponseInterface

#### close()

```php
void close()
```

## CacheItemPoolInterface

**命名空间**: `Psr\Cache`

CacheItemPoolInterface generates CacheItemInterface objects.The primary purpose of Cache\CacheItemPoolInterface is to accept a key fromthe Calling Library and return the associated Cache\CacheItemInterface object.It is also the primary point of interaction with the entire cache collection.All configuration and initialization of the Pool is left up to anImplementing Library.

**这是一个接口**

### 方法

#### getItem()

```php
Psr\Cache\CacheItemInterface getItem(string $key)
```

* Returns a Cache Item representing the specified key. * * This method must always return a CacheItemInterface object, even in case of * a cache miss. It MUST NOT return null. * * @param string $key * The key for which to return the corresponding Cache Item. * * @throws InvalidArgumentException * If the $key string is not a legal value a \Psr\Cache\InvalidArgumentException * MUST be thrown. * * @return CacheItemInterface * The corresponding Cache Item.

#### getItems()

```php
iterable getItems(array $keys = array (
))
```

* Returns a traversable set of cache items. * * @param string[] $keys * An indexed array of keys of items to retrieve. * * @throws InvalidArgumentException * If any of the keys in $keys are not a legal value a \Psr\Cache\InvalidArgumentException * MUST be thrown. * * @return iterable * An iterable collection of Cache Items keyed by the cache keys of * each item. A Cache item will be returned for each key, even if that * key is not found. However, if no keys are specified then an empty * traversable MUST be returned instead.

#### hasItem()

```php
bool hasItem(string $key)
```

* Confirms if the cache contains specified cache item. * * Note: This method MAY avoid retrieving the cached value for performance reasons. * This could result in a race condition with CacheItemInterface::get(). To avoid * such situation use CacheItemInterface::isHit() instead. * * @param string $key * The key for which to check existence. * * @throws InvalidArgumentException * If the $key string is not a legal value a \Psr\Cache\InvalidArgumentException * MUST be thrown. * * @return bool * True if item exists in the cache, false otherwise.

#### clear()

```php
bool clear()
```

* Deletes all items in the pool. * * @return bool * True if the pool was successfully cleared. False if there was an error.

#### deleteItem()

```php
bool deleteItem(string $key)
```

* Removes the item from the pool. * * @param string $key * The key to delete. * * @throws InvalidArgumentException * If the $key string is not a legal value a \Psr\Cache\InvalidArgumentException * MUST be thrown. * * @return bool * True if the item was successfully removed. False if there was an error.

#### deleteItems()

```php
bool deleteItems(array $keys)
```

* Removes multiple items from the pool. * * @param string[] $keys * An array of keys that should be removed from the pool. * * @throws InvalidArgumentException * If any of the keys in $keys are not a legal value a \Psr\Cache\InvalidArgumentException * MUST be thrown. * * @return bool * True if the items were successfully removed. False if there was an error.

#### save()

```php
bool save(Psr\Cache\CacheItemInterface $item)
```

* Persists a cache item immediately. * * @param CacheItemInterface $item * The cache item to save. * * @return bool * True if the item was successfully persisted. False if there was an error.

#### saveDeferred()

```php
bool saveDeferred(Psr\Cache\CacheItemInterface $item)
```

* Sets a cache item to be persisted later. * * @param CacheItemInterface $item * The cache item to save. * * @return bool * False if the item could not be queued or if a commit was attempted and failed. True otherwise.

#### commit()

```php
bool commit()
```

* Persists any deferred cache items. * * @return bool * True if all not-yet-saved items were successfully saved or there were none. False otherwise.

## CacheInterface

**命名空间**: `Psr\SimpleCache`

**这是一个接口**

### 方法

#### get()

```php
mixed get(string $key, mixed $default = NULL)
```

* Fetches a value from the cache. * * @param string $key The unique key of this item in the cache. * @param mixed $default Default value to return if the key does not exist. * * @return mixed The value of the item from the cache, or $default in case of cache miss. * * @throws \Psr\SimpleCache\InvalidArgumentException * MUST be thrown if the $key string is not a legal value.

#### set()

```php
bool set(string $key, mixed $value, DateInterval|int|null $ttl = NULL)
```

* Persists data in the cache, uniquely referenced by a key with an optional expiration TTL time. * * @param string $key The key of the item to store. * @param mixed $value The value of the item to store, must be serializable. * @param null|int|\DateInterval $ttl Optional. The TTL value of this item. If no value is sent and * the driver supports TTL then the library may set a default value * for it or let the driver take care of that. * * @return bool True on success and false on failure. * * @throws \Psr\SimpleCache\InvalidArgumentException * MUST be thrown if the $key string is not a legal value.

#### delete()

```php
bool delete(string $key)
```

* Delete an item from the cache by its unique key. * * @param string $key The unique cache key of the item to delete. * * @return bool True if the item was successfully removed. False if there was an error. * * @throws \Psr\SimpleCache\InvalidArgumentException * MUST be thrown if the $key string is not a legal value.

#### clear()

```php
bool clear()
```

* Wipes clean the entire cache's keys. * * @return bool True on success and false on failure.

#### getMultiple()

```php
iterable getMultiple(iterable $keys, mixed $default = NULL)
```

* Obtains multiple cache items by their unique keys. * * @param iterable&lt;string&gt; $keys A list of keys that can be obtained in a single operation. * @param mixed $default Default value to return for keys that do not exist. * * @return iterable&lt;string, mixed&gt; A list of key =&gt; value pairs. Cache keys that do not exist or are stale will have $default as value. * * @throws \Psr\SimpleCache\InvalidArgumentException * MUST be thrown if $keys is neither an array nor a Traversable, * or if any of the $keys are not a legal value.

#### setMultiple()

```php
bool setMultiple(iterable $values, DateInterval|int|null $ttl = NULL)
```

* Persists a set of key =&gt; value pairs in the cache, with an optional TTL. * * @param iterable $values A list of key =&gt; value pairs for a multiple-set operation. * @param null|int|\DateInterval $ttl Optional. The TTL value of this item. If no value is sent and * the driver supports TTL then the library may set a default value * for it or let the driver take care of that. * * @return bool True on success and false on failure. * * @throws \Psr\SimpleCache\InvalidArgumentException * MUST be thrown if $values is neither an array nor a Traversable, * or if any of the $values are not a legal value.

#### deleteMultiple()

```php
bool deleteMultiple(iterable $keys)
```

* Deletes multiple cache items in a single operation. * * @param iterable&lt;string&gt; $keys A list of string-based keys to be deleted. * * @return bool True if the items were successfully removed. False if there was an error. * * @throws \Psr\SimpleCache\InvalidArgumentException * MUST be thrown if $keys is neither an array nor a Traversable, * or if any of the $keys are not a legal value.

#### has()

```php
bool has(string $key)
```

* Determines whether an item is present in the cache. * * NOTE: It is recommended that has() is only to be used for cache warming type purposes * and not to be used within your live applications operations for get/set, as this method * is subject to a race condition where your has() will return true and immediately after, * another script can remove it making the state of your app out of date. * * @param string $key The cache item key. * * @return bool * * @throws \Psr\SimpleCache\InvalidArgumentException * MUST be thrown if the $key string is not a legal value.

## LoggerInterface

**命名空间**: `Psr\Log`

Describes a logger instance.The message MUST be a string or object implementing __toString().The message MAY contain placeholders in the form: {foo} where foowill be replaced by the context data in key "foo".The context array can contain arbitrary data. The only assumption thatcan be made by implementors is that if an Exception instance is givento produce a stack trace, it MUST be in a key named "exception".See https://github.com/php-fig/fig-standards/blob/master/accepted/PSR-3-logger-interface.mdfor the full interface specification.

**这是一个接口**

### 方法

#### emergency()

```php
void emergency(Stringable|string $message, array $context = array (
))
```

* System is unusable. * * @param mixed[] $context

#### alert()

```php
void alert(Stringable|string $message, array $context = array (
))
```

* Action must be taken immediately. * * Example: Entire website down, database unavailable, etc. This should * trigger the SMS alerts and wake you up. * * @param mixed[] $context

#### critical()

```php
void critical(Stringable|string $message, array $context = array (
))
```

* Critical conditions. * * Example: Application component unavailable, unexpected exception. * * @param mixed[] $context

#### error()

```php
void error(Stringable|string $message, array $context = array (
))
```

* Runtime errors that do not require immediate action but should typically * be logged and monitored. * * @param mixed[] $context

#### warning()

```php
void warning(Stringable|string $message, array $context = array (
))
```

* Exceptional occurrences that are not errors. * * Example: Use of deprecated APIs, poor use of an API, undesirable things * that are not necessarily wrong. * * @param mixed[] $context

#### notice()

```php
void notice(Stringable|string $message, array $context = array (
))
```

* Normal but significant events. * * @param mixed[] $context

#### info()

```php
void info(Stringable|string $message, array $context = array (
))
```

* Interesting events. * * Example: User logs in, SQL logs. * * @param mixed[] $context

#### debug()

```php
void debug(Stringable|string $message, array $context = array (
))
```

* Detailed debug information. * * @param mixed[] $context

#### log()

```php
void log($level, Stringable|string $message, array $context = array (
))
```

* Logs with an arbitrary level. * * @param mixed $level * @param mixed[] $context * * @throws \Psr\Log\InvalidArgumentException

## LoggerFactoryInterface

**命名空间**: `kuiper\logger`

**这是一个接口**

### 方法

#### create()

```php
Psr\Log\LoggerInterface create(?string $className = NULL)
```

* Creates logger for the class.

