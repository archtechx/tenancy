<?php

declare(strict_types=1);

namespace Stancl\Tenancy\Overrides;

use BackedEnum;
use Illuminate\Routing\Route;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Stancl\Tenancy\Resolvers\PathTenantResolver;
use Stancl\Tenancy\Resolvers\RequestDataTenantResolver;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * This class is used in place of the default UrlGenerator when UrlGeneratorBootstrapper is enabled.
 *
 * TenancyUrlGenerator does a few extra things:
 *   - Autofills the tenant parameter in the tenant context with the current tenant.
 *     This is done either by:
 *       - URL::defaults() -- if UrlGeneratorBootstrapper::$addTenantParameterToDefaults is enabled.
 *         This generally has the best support since tools like e.g. Ziggy read defaults().
 *       - Automatically passing ['tenant' => ...] to each route() call -- if TenancyUrlGenerator::$passTenantParameterToRoutes is enabled
 *         This is a more universal solution since it supports both path identification and query parameter identification.
 *
 *   - Prepends route names with the tenant route name prefix ('tenant.' by default,
 *     configurable at tenant_route_name_prefix under PathTenantResolver) if $prefixRouteNames is enabled.
 *     This is primarily useful when using route cloning with path identification.
 *
 * Affected methods: route(), toRoute(), temporarySignedRoute(), signedRoute() (the last two via the route() override).
 *
 * To bypass this behavior on any single affected method call, pass the $bypassParameter as true (['central' => true] by default).
 */
class TenancyUrlGenerator extends UrlGenerator
{
    /**
     * Parameter which works as a flag for bypassing the behavior modification of the affected methods.
     *
     * For example, in tenant context:
     * Route::get('/', ...)->name('home');
     * // query string identification
     * Route::get('/tenant', ...)->middleware(InitializeTenancyByRequestData::class)->name('tenant.home');
     * - route('home') => app.test/tenant?tenant=tenantKey
     * - route('home', [$bypassParameter => true]) => app.test/
     * - route('tenant.home', [$bypassParameter => true]) => app.test/tenant -- no query string added
     *
     * Note: UrlGeneratorBootstrapper::$addTenantParameterToDefaults is not affected by this, though
     * it doesn't matter since it doesn't pass any extra parameters when not needed.
     *
     * @see Stancl\Tenancy\Bootstrappers\UrlGeneratorBootstrapper
     */
    public static string $bypassParameter = 'central';

    /**
     * Should route names passed to the affected methods
     * get prefixed with the tenant route name prefix.
     *
     * This is useful when using e.g. path identification with third-party packages
     * where you don't have control over all route() calls or don't want to change
     * too many files. Often this will be when using route cloning.
     *
     * Routes without a prefixed equivalent are treated as central routes,
     * so their name doesn't get prefixed and the tenant parameter isn't added.
     */
    public static bool $prefixRouteNames = false;

    /**
     * Should the tenant parameter be passed to the affected methods.
     *
     * This is useful with path or query parameter identification. The former can be handled
     * more elegantly using UrlGeneratorBootstrapper::$addTenantParameterToDefaults.
     *
     * @see Stancl\Tenancy\Bootstrappers\UrlGeneratorBootstrapper
     */
    public static bool $passTenantParameterToRoutes = false;

    /**
     * Route name overrides.
     *
     * Overrides take precedence over $prefixRouteNames. If the overriding route
     * doesn't exist, a RouteNotFoundException is thrown.
     *
     * Note: This behavior can be bypassed using $bypassParameter just like
     * $prefixRouteNames and $passTenantParameterToRoutes.
     *
     * Example from a Jetstream integration:
     * [
     *     'profile.show' => 'tenant.profile.show',
     *     'two-factor.login' => 'tenant.two-factor.login',
     * ]
     *
     * In the tenant context:
     * - `route('profile.show')` will return a URL as if you called `route('tenant.profile.show')`.
     * - `route('profile.show', ['central' => true])` will return a URL as if you called `route('profile.show')`.
     */
    public static array $overrides = [];

    /**
     * Follow the query_parameter config instead of the tenant_parameter_name (path identification) config.
     *
     * This only has an effect when:
     *   - $passTenantParameterToRoutes is enabled, and
     *   - the tenant_parameter_name config for the path resolver differs from the query_parameter config for the request data resolver.
     *
     * In such a case, instead of adding ['tenant' => '...'] to the route parameters (or whatever your tenant_parameter_name is if not 'tenant'),
     * the query_parameter will be passed instead, e.g. ['team' => '...'] if your query_parameter config is 'team'.
     *
     * This is enabled by default because typically you will not need $passTenantParameterToRoutes with path identification.
     * UrlGeneratorBootstrapper::$addTenantParameterToDefaults is recommended instead when using path identification.
     *
     * On the other hand, when using request data identification (specifically query string) you WILL need to pass the parameter
     * directly to route() calls, therefore you would use $passTenantParameterToRoutes to avoid having to do that manually.
     */
    public static bool $passQueryParameter = true;

    /**
     * Override the route() method to generate the URL for the route with the overridden
     * or prefixed name instead of the passed one.
     *
     * The route is passed to parent::toRoute() since its parameters
     * are already resolved, and the toRoute() override would resolve them again.
     *
     * Affects temporarySignedRoute() and signedRoute() as well since they call route() under the hood.
     */
    public function route($name, $parameters = [], $absolute = true)
    {
        if ($name instanceof BackedEnum) {
            $name = $name->value;

            if (! is_string($name)) {
                throw new InvalidArgumentException('Attribute [name] expects a string backed enum.');
            }
        }

        [$replacement, $parameters] = $this->resolveRouteInputs(Arr::wrap($parameters), $name);

        $route = $replacement ?? $this->routes->getByName($name);

        return $route
            ? parent::toRoute($route, $parameters, $absolute)
            : parent::route($name, $parameters, $absolute);
    }

    /**
     * Override the toRoute() method to swap the passed route for the one with the overridden
     * or prefixed name, and to add the tenant parameter when in tenant context.
     */
    public function toRoute($route, $parameters, $absolute)
    {
        [$replacement, $parameters] = $this->resolveRouteInputs(Arr::wrap($parameters), $route->getName());

        return parent::toRoute($replacement ?? $route, $parameters, $absolute);
    }

    /**
     * Return bool indicating if the bypass parameter was in $parameters.
     */
    protected function routeBehaviorModificationBypassed(mixed $parameters): bool
    {
        if (isset($parameters[static::$bypassParameter])) {
            return (bool) $parameters[static::$bypassParameter];
        }

        return false;
    }

    /**
     * Takes an array of parameters and a route name to return the route that should be used
     * instead of the one with the passed name (null if the original route should be used),
     * and the route parameters with the tenant parameter added.
     *
     * The replacement route is the one with the overridden name, or the one with the prefixed
     * name if it exists. If the prefixed route doesn't exist, the route is a central route,
     * so the tenant parameter isn't added.
     *
     * To skip these modifications, pass the bypass parameter in route parameters.
     * Before returning the route inputs, the bypass parameter is removed from the parameters.
     *
     * @return array{Route|null, array}
     */
    protected function resolveRouteInputs(array $parameters, string|null $name): array
    {
        $bypassed = $this->routeBehaviorModificationBypassed($parameters);

        unset($parameters[static::$bypassParameter]);

        if ($bypassed) {
            return [null, $parameters];
        }

        $replacement = null;

        if (! is_null($name)) {
            if (! is_null($override = $this->routeNameOverride($name))) {
                $replacement = $this->routes->getByName($override)
                    ?? throw new RouteNotFoundException("Route [{$override}] not defined.");
            } elseif (($prefixedName = $this->prefixRouteName($name)) !== $name) {
                $replacement = $this->routes->getByName($prefixedName);

                if (is_null($replacement)) {
                    return [null, $parameters];
                }
            }
        }

        return [$replacement, $this->addTenantParameter($parameters)];
    }

    /**
     * If $prefixRouteNames is true, prefix the passed route name.
     */
    protected function prefixRouteName(string $name): string
    {
        $tenantPrefix = PathTenantResolver::tenantRouteNamePrefix();

        if (static::$prefixRouteNames && ! str($name)->startsWith($tenantPrefix)) {
            $name = $tenantPrefix . $name;
        }

        return $name;
    }

    /**
     * If `tenant()` isn't null, add the tenant parameter to the passed parameters.
     */
    protected function addTenantParameter(array $parameters): array
    {
        if (tenant() && static::$passTenantParameterToRoutes) {
            if (static::$passQueryParameter) {
                $queryParameterName = RequestDataTenantResolver::queryParameterName();
                if ($queryParameterName !== null) {
                    return array_merge($parameters, [$queryParameterName => RequestDataTenantResolver::payloadValue(tenant())]);
                }
            }

            return array_merge($parameters, [PathTenantResolver::tenantParameterName() => PathTenantResolver::tenantParameterValue(tenant())]);
        } else {
            return $parameters;
        }
    }

    protected function routeNameOverride(string $name): string|null
    {
        return static::$overrides[$name] ?? null;
    }
}
