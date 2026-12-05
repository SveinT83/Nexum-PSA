<?php

// ---------------------------------------------------------------------------------------------------------------------------------------------------
// Use Domain Architecture route file in the module folder, Read module-architecture.md for more info.
// ---------------------------------------------------------------------------------------------------------------------------------------------------

use Illuminate\Support\Facades\Route;

// Nextcloud Talk webhook — public, no auth.
// Loaded before the auth:sanctum group so the route is accessible without authentication.
// Legitimacy is verified via HMAC-SHA256 signature headers from Nextcloud.
$tdpsaLoadingPublicApiRoutes = true;
require app_path('Modules/Nextcloud/api.php');
unset($tdpsaLoadingPublicApiRoutes);

require app_path('Modules/Relationship/api-public.php');

// Cloud Factory notifications use a provider-managed shared header key.
$tdpsaLoadingCloudFactoryPublicRoutes = true;
require app_path('Modules/Integration/routes.php');
unset($tdpsaLoadingCloudFactoryPublicRoutes);

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('agent-access/readiness', [\App\Modules\Integration\Controllers\Api\V1\AgentAccessController::class, 'readiness'])
        ->middleware('throttle:60,1')->name('agent-access.readiness');
    $bookingPublicApiRoutes = true;
    require app_path('Modules/Booking/routes.php');
    unset($bookingPublicApiRoutes);

    $userManagementPublicApiRoutes = true;
    require app_path('Modules/UserManagement/routes.php');
    unset($userManagementPublicApiRoutes);

    // Sales owns its exact public quote capability and existing portal-session API branches.
    $intakePublicApiRoutes = true;
    require app_path('Modules/Intake/routes.php');
    unset($intakePublicApiRoutes);

    $salesPublicApiRoutes = true;
    require app_path('Modules/Sales/routes.php');
    unset($salesPublicApiRoutes);
    $commercialPublicApiRoutes = true;
    require app_path('Modules/Commercial/routes.php');
    unset($commercialPublicApiRoutes);

    $economyPortalApiRoutes = true;
    require app_path('Modules/Economy/routes.php');
    unset($economyPortalApiRoutes);

    $clientsPortalApiRoutes = true;
    require app_path('Modules/Clients/routes.php');
    unset($clientsPortalApiRoutes);

    $knowledgePortalApiRoutes = true;
    require app_path('Modules/Knowledge/routes.php');
    unset($knowledgePortalApiRoutes);

    $documentationPortalApiRoutes = true;
    require app_path('Modules/Documentation/routes.php');
    unset($documentationPortalApiRoutes);

    $notificationPortalApiRoutes = true;
    require app_path('Modules/Notification/routes.php');
    unset($notificationPortalApiRoutes);

    // ------------------------------------------------------------------------------------------
    // Protected routes
    // ------------------------------------------------------------------------------------------
    Route::middleware('auth:sanctum')->group(function () {

        // ------------------------------------------------------------------------------------------
        // Module API routes
        // ------------------------------------------------------------------------------------------
        $tdpsaLoadingApiRoutes = true;
        require app_path('Modules/Booking/routes.php');
        require app_path('Modules/Asset/routes.php');
        require app_path('Modules/UserManagement/routes.php');
        require app_path('Modules/Workday/routes.php');
        require app_path('Modules/Calendar/routes.php');
        require app_path('Modules/Ticket/routes.php');
        require app_path('Modules/Task/routes.php');
        unset($tdpsaLoadingApiRoutes);

        foreach (glob(app_path('Modules/*/api.php')) as $routeFile) {
            require $routeFile;
        }

    });
});
