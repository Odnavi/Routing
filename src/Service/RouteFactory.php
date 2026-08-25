<?php

namespace Odnavi\Routing\Service;

use Odnavi\Core\Service\AttributeReader;
use Odnavi\Core\{CacheRegistry, Profiler};
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use Odnavi\Routing\Request;
use Odnavi\Routing\Attribute\{Operation, Route};

final class RouteFactory
{
    /** @var Route[] $routes */
    private static array $routes = [];

    /**
     * Неймспейсы, в которых искать классы с роутами.
     *
     * Что сюда попадёт — решает тот, кто вызывает registerNamespace(): роутинг
     * сканирует ровно зарегистрированное и ничего не знает о том, из скольких
     * приложений эти неймспейсы пришли.
     *
     * @var string[]
     */
    private static array $namespaces = [];

    /**
     * Регистрирует неймспейс, классы которого нужно просканировать на роуты.
     *
     * @param string $namespace Неймспейс с контроллерами.
     */
    public static function registerNamespace(string $namespace): void
    {
        self::$namespaces[] = $namespace;
    }

    /**
     * Собирает карту маршрутов.
     */
    public static function load(): void
    {
        $cache    = CacheRegistry::get();
        $cacheKey = self::cacheKey();
        $cached   = $cache->get($cacheKey);
        // Кэш валиден, только если это массив настоящих Route. После переезда
        // класса (например, Core\Attribute\Route → Routing\Attribute\Route)
        // старый сериализованный кэш разворачивается в __PHP_Incomplete_Class —
        // такой игнорируем и пересобираем карту (кэш перезапишется ниже).
        if (is_array($cached) && ($cached === [] || current($cached) instanceof Route)) {
            self::$routes = $cached;
            return;
        }

        self::$routes = [];

        foreach (self::$namespaces as $namespace) {
            ClassScanner::scan($namespace, function ($collection, ReflectionClass $reflection) {
                $group = '';

                /** @var Route[] $classRoutes */
                $classRoutes = AttributeReader::getForClass($reflection, Route::class);
                $classRoute  = $classRoutes[0] ?? null;
                if ($classRoute) {
                    $group = $classRoute->getPath();
                }

                // Класс-level preHandle — дефолтный гвард для всех ручек контроллера.
                $classPreHandle = $classRoute?->getPreHandleName();

                foreach (AttributeReader::getForMethods($reflection, attributeClass: Route::class) as ['method' => $method, 'attrs' => $attrs]) {
                    /** @var Route $route */
                    foreach ($attrs as $route) {
                        $group && $route->setGroup($group);
                        self::applyPreHandle($reflection, $route, $classPreHandle);

                        self::$routes[] = $route;
                        $collection[] = $route->setCallback([$reflection->getName(), $method->getName()]);
                    }
                }

                // Авто-операции класса (#[Get], #[Post], ...) — сами являются Route.
                foreach ($reflection->getAttributes(Operation::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    /** @var Operation $operation */
                    $operation = $attribute->newInstance();
                    $group && $operation->setGroup($group);
                    self::applyPreHandle($reflection, $operation, $classPreHandle);

                    self::$routes[] = $operation;
                    $collection[]   = $operation->setCallback([$reflection->getName(), $operation->getHandler()]);
                }

                return $collection;
            }, static fn(string $class): bool => str_ends_with($class, 'Controller'));
        }

        // Пустая карта — почти всегда неоптимизированный автолоадер: ClassScanner
        // ходит по getClassMap(), и без `composer dump-autoload -o` там пусто.
        // Кэшировать такое нельзя: приложение залипло бы в сплошном 404.
        self::$routes && $cache->set($cacheKey, self::$routes, self::cacheTtl());
    }

    /**
     * Ключ кэша карты маршрутов.
     *
     * Ключ один на процесс: разводить карты разных хостов друг от друга —
     * задача самого кэша (у клиента задан префикс), а не роутинга.
     *
     * @return string Ключ в кэше.
     */
    private static function cacheKey(): string
    {
        return 'route_map';
    }

    /**
     * Время жизни кэша карты маршрутов.
     *
     * Бессрочный кэш — главный источник «маршрут не найден» после деплоя новых
     * ручек: карта в Redis не протухает сама, и о ней просто забывают. TTL
     * ограничивает такую поломку минутами; пересборка стоит одного сканирования
     * classmap. Настраивается `ROUTE_CACHE_TTL` (0 — снова бессрочно).
     *
     * @return ?int Секунды либо null (без ограничения).
     */
    private static function cacheTtl(): ?int
    {
        $ttl = getenv('ROUTE_CACHE_TTL');
        $ttl = $ttl === false ? 300 : (int) $ttl;

        return $ttl > 0 ? $ttl : null;
    }

    /**
     * Сбрасывает кэш карты маршрутов.
     */
    public static function dropCache(): void
    {
        CacheRegistry::get()->delete(self::cacheKey());
    }

    /**
     * Проставляет маршруту path-параметры и резолвнутый preHandle.
     * Если у ручки нет своего preHandle — применяется класс-level дефолт.
     */
    private static function applyPreHandle(ReflectionClass $reflection, Route $route, ?string $classPreHandle): void
    {
        $name = $route->getPreHandleName() ?? $classPreHandle;
        if (!$name) {
            return;
        }

        try {
            preg_match_all('/\{(\w+)\}/', (string) $route->getPath(), $matches);
            $route
                ->setPathParams($matches[1])
                ->setPreHandle(self::resolvePreHandle($reflection, $name));
        } catch (ReflectionException) {}
    }

    /**
     * Резолвит значение preHandle: callable-строка ('Class::method' / глобальная
     * функция) — как есть; иначе — метод контроллера [класс, метод].
     *
     * @return array{0: string, 1: string}|string
     * @throws ReflectionException Если имя-метод не найден в контроллере.
     */
    private static function resolvePreHandle(ReflectionClass $reflection, string $name): array|string
    {
        if (str_contains($name, '::') || function_exists($name)) {
            return $name;
        }

        return [$reflection->getName(), $reflection->getMethod($name)->getName()];
    }

    public static function get(Request $request): ?Route
    {
        $requestPath   = $request->getPathInfo();
        $requestMethod = $request->getMethod();

        Profiler::startTimer('search route');

        self::load();

        $found = null;
        foreach (self::$routes as $route) {
            $path = $route->getPattern();
            if (!in_array($requestMethod, $route->getMethods())) {
                continue;
            }

            if ($path === $requestPath) {
                $found = $route;
                break;
            }

            if ($args = self::isPathMatch($requestPath, $path, $route->getRequirements())) {
                $found = $route->setArgs($args);
                break;
            }
        }

        Profiler::stopTimer();
        return $found;
    }

    /**
     * HTTP-методы, зарегистрированные на указанный путь.
     *
     * Нужно для диагностики 404: отличает «пути нет в карте» от «путь есть,
     * но не тем методом».
     *
     * @param string $path Путь запроса.
     *
     * @return string[] Методы всех маршрутов, чей шаблон совпал с путём.
     */
    public static function methodsForPath(string $path): array
    {
        $methods = [];
        foreach (self::$routes as $route) {
            $pattern = $route->getPattern();

            if ($pattern === $path || self::isPathMatch($path, $pattern, $route->getRequirements())) {
                $methods = [...$methods, ...$route->getMethods()];
            }
        }

        return array_values(array_unique($methods));
    }

    private static function getRoutes(): array
    {
        $routes = [];
        foreach (self::$routes as $route) {
            $routes[] = [
                'path'         => $route->getGroup() . $route->getPath(),
                'methods'      => $route->getMethods(),
                'requirements' => $route->getRequirements(),
                'pre_handle'   => $route->getPreHandle(),
                'handler'      => $route->getCallback(),
            ];
        }

        return $routes;
    }

    public static function getAllRoutes(): array
    {
        return self::getRoutes();
    }

    private static function isPathMatch(string $requestPath, string $routePath, array $requirements): array
    {
        $pattern = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_-]*)}/', function ($matches) use ($requirements) {
            $paramName = $matches[1];
            $regex     = $requirements[$paramName] ?? '[^\/]+'; // Если нет требования, любой символ кроме "/"
            return "(?P<$paramName>$regex)";
        }, $routePath);

        $params = [];
        if (!preg_match( "~^$pattern$~", $requestPath, $matches)) {
            return $params;
        }

        foreach ($matches as $key => $value) {
            !is_int($key) && $params[$key] = $value;
        }

        return $params;
    }
}
