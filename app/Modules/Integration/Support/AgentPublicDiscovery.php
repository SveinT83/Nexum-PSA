<?php

namespace App\Modules\Integration\Support;

use App\Models\Clients\Client;
use App\Modules\Booking\Controllers\Api\V1\BookingController;
use App\Modules\Booking\Support\BookingApiErrors;
use App\Modules\Intake\Controllers\Api\V1\PublicIntakeController;
use App\Modules\Intake\Models\IntakeForm;
use App\Modules\Intake\Support\IntakePublicThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use stdClass;

final class AgentPublicDiscovery
{
    public const PACKAGE = 'public_booking_intake';

    private const SERVICES = 'nexum.booking.public_services';

    private const CONTEXT = 'nexum.booking.public_context';

    private const SLOTS = 'nexum.booking.public_slots';

    private const FORM = 'nexum.intake.public_form';

    private const BOOKING_STACK = [SubstituteBindings::class, BookingApiErrors::class, ThrottleRequests::class.':booking-public-read'];

    private const INTAKE_STACK = [SubstituteBindings::class, IntakePublicThrottle::class.':60'];

    private const ROUTES = [
        self::SERVICES => ['booking.public.services', '/api/v1/booking/public/services', BookingController::class.'@publicServices', ['page', 'per_page']],
        self::CONTEXT => ['booking.public.context', '/api/v1/booking/public/services/{setting}', BookingController::class.'@publicContext', []],
        self::SLOTS => ['booking.public.slots', '/api/v1/booking/public/services/{setting}/slots', BookingController::class.'@publicSlots', ['date', 'technician_id', 'limit']],
        self::FORM => ['intake.public.forms.show', '/api/v1/public/intake/forms/{form}', PublicIntakeController::class.'@show', []],
    ];

    public static function definitions(): array
    {
        $booking = ['permission' => 'booking.view', 'pack' => self::PACKAGE];
        $client = ['client_id' => 'id'];
        $service = $client + ['slug' => 'public_form_slug'];

        return [
            self::SERVICES => $booking + ['description' => 'List published services people can book for a customer. Uses the public Booking rate limit.',
                'fields' => $client + ['page' => 'id?', 'per_page' => 'limit?']],
            self::CONTEXT => $booking + ['description' => 'Read the public description, availability rules and technician choices for one published booking service.', 'fields' => $service],
            self::SLOTS => $booking + ['write' => true,
                'description' => 'Find available public slots for one published service. Nexum may initialize a technician’s calendar defaults when checking availability. No appointment or booking request is created.',
                'fields' => $service + ['date' => 'date?', 'technician_id' => 'id?', 'limit' => 'limit?']],
            self::FORM => ['permission' => 'intake.view', 'pack' => self::PACKAGE,
                'description' => 'Read the publicly displayed Intake form and fields. A form assigned to a specific customer requires a grant for that customer.',
                'fields' => $client + ['slug' => 'public_form_slug']],
        ];
    }

    public static function nativeOperations(): array
    {
        return array_map(static fn (array $route): array => ['method' => 'GET', 'path' => $route[1], 'parity' => ['status' => 'verified',
            'evidence' => 'Uses the same anonymous GET handler, public projection, visibility and native rate limiter. Direct MCP also checks a named customer grant.']], self::ROUTES);
    }

    public static function read(Request $request, stdClass $principal, string $tool, array $args): array
    {
        $client = (int) $args['client_id'];
        abort_unless(self::visible($request, $principal) && AgentAccessIdentity::grants($principal)->where('tool', $tool)->where('client_id', $client)
            ->where('object_id', 0)->exists(), 403);
        Client::query()->findOrFail($client);
        [$name, $path, $action, $query] = self::ROUTES[$tool];
        $slug = rawurlencode($args['slug'] ?? '');
        $path = strtr($path, ['{setting}' => $slug, '{form}' => $slug]);
        $router = app(Router::class);
        $native = $router->getRoutes()->getByName('api.v1.'.$name);
        abort_unless($native && in_array('GET', $native->methods(), true) && $native->getActionName() === $action, 503);
        $route = clone $native;
        $middleware = $router->gatherRouteMiddleware($route);
        $expected = $tool === self::FORM ? self::INTAKE_STACK : self::BOOKING_STACK;
        abort_if(array_diff($middleware, $expected) || array_diff($expected, $middleware), 503);

        $anonymous = Request::create($path, 'GET', Arr::only($args, $query), server: ['REMOTE_ADDR' => $request->ip(), 'HTTP_ACCEPT' => 'application/json']);
        $anonymous->setUserResolver(static fn () => null);
        $route->bind($anonymous);
        $anonymous->setRouteResolver(static fn () => $route);
        $response = app(Pipeline::class)->send($anonymous)->through($middleware)
            ->then(fn (Request $public): JsonResponse => self::respond($public, $tool, $client));

        return $response->getData(true);
    }

    public static function visible(Request $request, stdClass $principal): bool
    {
        return $principal->kind === 'agent' ? $request->user()->checkPermissionTo('client.view', 'web')
            : app(DomainApiAuthorization::class)->permits($request, 'client.view');
    }

    private static function respond(Request $request, string $tool, int $client): JsonResponse
    {
        if ($tool === self::FORM) {
            $form = $request->route('form');
            if ($form->scopeType() === IntakeForm::SCOPE_CLIENT || $form->scopeClientId() !== null) {
                abort_unless($form->scopeClientId() === $client, 404);
            }

            return app(PublicIntakeController::class)->show($request, $form);
        }

        $booking = app(BookingController::class);

        return match ($tool) {
            self::SERVICES => $booking->publicServices($request),
            self::CONTEXT => $booking->publicContext($request, $request->route('setting')),
            self::SLOTS => $booking->publicSlots($request, $request->route('setting')),
        };
    }
}
