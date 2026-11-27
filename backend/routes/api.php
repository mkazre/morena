<?php

use App\Http\Controllers\Api\V1;
use Illuminate\Support\Facades\Route;

/*
| Morena CRM API — handover §4. All routes are prefixed /api/v1.
| Role groups map to Spatie roles: admin, branch_manager, hr, agent, landlord, tenant.
*/

$sales = 'role:admin|branch_manager|agent';
$staffRoles = 'role:admin|branch_manager|hr|finance|agent';
$hr = 'role:admin|hr';

Route::prefix('v1')->group(function () use ($sales, $staffRoles, $hr) {

    // ---- Public ---------------------------------------------------------------
    Route::post('auth/login', [V1\AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('auth/two-factor-challenge', [V1\AuthController::class, 'twoFactorChallenge'])->middleware('throttle:10,1');
    // Mobile app (bearer token instead of the browser session cookie).
    Route::post('auth/token', [V1\AuthController::class, 'token'])->middleware('throttle:10,1');
    Route::post('auth/forgot-password', [V1\AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('auth/reset-password', [V1\AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    // Branding for the sign-in page, footer and emails (no secrets in it).
    Route::get('branding', [V1\BrandingController::class, 'show'])->middleware('throttle:120,1');

    // Client upload links (no auth — token + expiry validated server-side, §7)
    Route::get('upload-links/{token}', [V1\PublicUploadController::class, 'show'])
        ->where('token', '[a-z0-9]{6,64}')->middleware('throttle:60,1');
    Route::post('upload-links/{token}/submit', [V1\PublicUploadController::class, 'submit'])
        ->where('token', '[a-z0-9]{6,64}')->middleware('throttle:20,1');

    // ---- Authenticated --------------------------------------------------------
    Route::middleware(['auth:sanctum', \App\Http\Middleware\ApiKeyScope::class])->group(function () use ($sales, $staffRoles, $hr) {
        Route::post('auth/logout', [V1\AuthController::class, 'logout']);
        Route::post('auth/token/revoke', [V1\AuthController::class, 'revokeToken']);
        Route::get('auth/me', [V1\AuthController::class, 'me']);
        Route::put('auth/password', [V1\AuthController::class, 'updatePassword']);
        Route::post('auth/two-factor/setup', [V1\AuthController::class, 'twoFactorSetup']);
        Route::post('auth/two-factor/confirm', [V1\AuthController::class, 'twoFactorConfirm']);
        Route::post('auth/two-factor/disable', [V1\AuthController::class, 'twoFactorDisable']);
        Route::get('auth/login-history', [V1\AuthController::class, 'loginHistory']);

        // Profile pictures (one per person — also used on their digital business card).
        Route::get('users/{user}/photo', [V1\ProfilePhotoController::class, 'show'])->whereNumber('user');
        Route::get('listings/{listing}/showday', [\App\Http\Controllers\ShowdayController::class, 'link'])->middleware($sales);
        Route::get('deals/{deal}/track', [\App\Http\Controllers\TrackController::class, 'link'])->middleware($sales);
        Route::post('deals/{deal}/track/reset', [\App\Http\Controllers\TrackController::class, 'reset'])->middleware($sales);
        Route::post('ai/draft', [V1\AssistantController::class, 'draft'])->middleware([$sales, 'throttle:30,1']);
        Route::post('me/push-token', [V1\PushTokenController::class, 'store']);
        Route::delete('me/push-token', [V1\PushTokenController::class, 'destroy']);
        Route::post('me/photo', [V1\ProfilePhotoController::class, 'storeMine'])->middleware($staffRoles);
        Route::delete('me/photo', [V1\ProfilePhotoController::class, 'destroyMine'])->middleware($staffRoles);

        // Dashboards
        Route::get('dashboard/admin', [V1\DashboardController::class, 'admin'])->middleware('role:admin');
        Route::get('dashboard/agent', [V1\DashboardController::class, 'agent'])->middleware('role:agent');
        Route::get('dashboard/manager', [V1\DashboardController::class, 'manager'])->middleware('role:admin|branch_manager');
        Route::get('dashboard/landlord', [V1\DashboardController::class, 'landlord'])->middleware('role:landlord');
        Route::get('dashboard/tenant', [V1\DashboardController::class, 'tenant'])->middleware('role:tenant');
        Route::get('analytics', [V1\AnalyticsController::class, 'index'])->middleware('role:admin');

        // Pipeline stages
        Route::get('pipeline-stages', [V1\PipelineStageController::class, 'index'])->middleware($staffRoles);
        Route::middleware('role:admin')->group(function () {
            Route::post('pipeline-stages', [V1\PipelineStageController::class, 'store']);
            Route::post('pipeline-stages/reorder', [V1\PipelineStageController::class, 'reorder']);
            Route::post('pipeline-stages/reset', [V1\PipelineStageController::class, 'reset']);
            Route::put('pipeline-stages/{stage}', [V1\PipelineStageController::class, 'update']);
            Route::delete('pipeline-stages/{stage}', [V1\PipelineStageController::class, 'destroy']);
        });

        // Deals / leads / listings (auto-scoped by role)
        // Rentals pipeline — separate from sales deals (agents see their own, branch managers their branch).
        Route::middleware($sales)->prefix('rentals')->group(function () {
            Route::get('/', [V1\RentalController::class, 'index']);
            Route::post('/', [V1\RentalController::class, 'store']);
            Route::get('import-template', [V1\RentalController::class, 'importTemplate']);
            Route::post('import', [V1\RentalController::class, 'import']);
            Route::get('stages', [V1\RentalStageController::class, 'index']);
            Route::middleware('role:admin')->group(function () {
                Route::post('stages', [V1\RentalStageController::class, 'store']);
                Route::post('stages/reorder', [V1\RentalStageController::class, 'reorder']);
                Route::post('stages/reset', [V1\RentalStageController::class, 'reset']);
                Route::put('stages/{stage}', [V1\RentalStageController::class, 'update']);
                Route::delete('stages/{stage}', [V1\RentalStageController::class, 'destroy']);
            });
            Route::get('{id}', [V1\RentalController::class, 'show'])->whereNumber('id');
            Route::put('{id}', [V1\RentalController::class, 'update'])->whereNumber('id');
            Route::delete('{id}', [V1\RentalController::class, 'destroy'])->whereNumber('id');
            Route::post('{id}/move', [V1\RentalController::class, 'move'])->whereNumber('id');
            Route::put('{id}/timeline', [V1\RentalController::class, 'timeline'])->whereNumber('id');
            Route::post('{id}/notes', [V1\RentalController::class, 'note'])->whereNumber('id');
            Route::post('{id}/lose', [V1\RentalController::class, 'lose'])->whereNumber('id');
            Route::post('{id}/reopen', [V1\RentalController::class, 'reopen'])->whereNumber('id');
        });
        // Rental money in the trust account — admin and finance.
        Route::middleware('role:admin|finance')->group(function () {
            Route::get('rentals/{id}/money', [V1\RentalController::class, 'show'])->whereNumber('id');
            Route::post('rentals/{id}/bill-rent', [V1\RentalController::class, 'billRent'])->whereNumber('id');
            Route::post('rentals/{id}/bill-deposit', [V1\RentalController::class, 'billDeposit'])->whereNumber('id');
            Route::post('rentals/{id}/pay-landlord', [V1\RentalController::class, 'payLandlord'])->whereNumber('id');
            Route::post('rentals/{id}/refund-deposit', [V1\RentalController::class, 'refundDeposit'])->whereNumber('id');
            Route::get('trust/overview', [V1\TrustController::class, 'overview']);
            Route::post('trust/interest', [V1\TrustController::class, 'interest']);
            Route::post('trust/bill-rent', [V1\TrustController::class, 'billAll']);
        });

        Route::middleware($sales)->group(function () {
            Route::get('deals', [V1\DealController::class, 'index']);
            Route::post('deals', [V1\DealController::class, 'store']);
            Route::get('deals/import-template', [V1\DealController::class, 'importTemplate']);
            Route::get('deals/{deal}', [V1\DealController::class, 'show'])->whereNumber('deal');
            Route::put('deals/{deal}', [V1\DealController::class, 'update']);
            Route::post('deals/{deal}/advance-stage', [V1\DealController::class, 'advance']);
            Route::put('deals/{deal}/timeline', [V1\DealController::class, 'timeline']);
            Route::post('deals/import', [V1\DealController::class, 'import']);
            Route::post('deals/{deal}/commission-rules', [V1\DealController::class, 'saveCommissionRule']);
            Route::delete('deals/{deal}/commission-rules/{rule}', [V1\DealController::class, 'deleteCommissionRule']);

            Route::get('leads', [V1\LeadController::class, 'index']);
            Route::post('leads', [V1\LeadController::class, 'store']);
            Route::get('leads/{lead}', [V1\LeadController::class, 'show'])->whereNumber('lead');
            Route::put('leads/{lead}', [V1\LeadController::class, 'update']);
            Route::post('leads/{lead}/convert', [V1\LeadController::class, 'convert']);

            Route::get('listings', [V1\ListingController::class, 'index']);
            Route::post('listings', [V1\ListingController::class, 'store']);
            Route::put('listings/{listing}', [V1\ListingController::class, 'update']);
            Route::delete('listings/{listing}', [V1\ListingController::class, 'destroy']);
        });

        // Commissions
        Route::get('commissions', [V1\CommissionController::class, 'index'])->middleware('role:admin|branch_manager|agent|finance');
        Route::middleware('role:admin|finance')->group(function () {
            Route::post('commissions/{commission}/mark-paid', [V1\CommissionController::class, 'markPaid']);
            Route::get('commissions/{commission}/payout', [V1\CommissionController::class, 'payout']);
            Route::post('commissions/{commission}/pay', [V1\CommissionController::class, 'pay']);
            Route::get('commission-payslips', [V1\PayslipController::class, 'commissionIndex']);
            Route::put('staff/{staff}/commission-tax', [V1\PayslipController::class, 'saveTaxSettings']);
        });
        // Archive: delete anything (admin, with a reason; finance / clean-ups also typed DELETE + emailed code) and restore it.
        Route::prefix('archive')->middleware('role:admin')->group(function () {
            Route::post('preview', [V1\ArchiveController::class, 'preview']);
            Route::post('delete', [V1\ArchiveController::class, 'delete']);
            Route::post('bulk-preview', [V1\ArchiveController::class, 'bulkPreview']);
            Route::post('bulk', [V1\ArchiveController::class, 'bulk']);
            Route::post('code', [V1\ArchiveController::class, 'sendCode'])->middleware('throttle:10,1');
            Route::get('/', [V1\ArchiveController::class, 'index']);
            Route::get('{batch}', [V1\ArchiveController::class, 'show'])->whereNumber('batch');
            Route::post('{batch}/restore', [V1\ArchiveController::class, 'restore'])->whereNumber('batch');
        });

        // Monthly top 3 selling / listing agents by gross commission.
        Route::get('top-agents', [V1\TopAgentsController::class, 'index'])->middleware('role:admin|branch_manager');
        Route::put('top-agents/settings', [V1\TopAgentsController::class, 'saveSettings'])->middleware('role:admin');

        // Company client database (office): clients, imports, birthdays & anniversaries, group mailings.
        Route::prefix('clients')->middleware('role:admin|branch_manager|hr')->group(function () {
            Route::get('/', [V1\ClientController::class, 'index']);
            Route::post('/', [V1\ClientController::class, 'store']);
            Route::post('import', [V1\ClientController::class, 'import']);
            Route::get('import-template', [V1\ClientController::class, 'importTemplate']);
            Route::post('sync', [V1\ClientController::class, 'sync']);
            Route::get('celebrations', [V1\ClientController::class, 'celebrations']);
            Route::get('messages', [V1\ClientController::class, 'messages']);
            Route::put('messages', [V1\ClientController::class, 'saveMessages']);
            Route::post('messages/test', [V1\ClientController::class, 'testMessage']);
            Route::get('audience', [V1\ClientController::class, 'audience']);
            Route::get('campaigns', [V1\ClientController::class, 'campaigns']);
            Route::post('campaigns', [V1\ClientController::class, 'storeCampaign']);
            Route::get('campaigns/{campaign}', [V1\ClientController::class, 'showCampaign']);
            Route::post('campaigns/{campaign}/send', [V1\ClientController::class, 'sendCampaign']);
            Route::delete('campaigns/{campaign}', [V1\ClientController::class, 'destroyCampaign']);
            Route::get('{client}', [V1\ClientController::class, 'show'])->whereNumber('client');
            Route::put('{client}', [V1\ClientController::class, 'update'])->whereNumber('client');
            Route::delete('{client}', [V1\ClientController::class, 'destroy'])->whereNumber('client');
            Route::post('{client}/properties', [V1\ClientController::class, 'addProperty'])->whereNumber('client');
            Route::delete('{client}/properties/{property}', [V1\ClientController::class, 'removeProperty'])->whereNumber('client');
        });

        // Payslips: everyone sees their own salary and commission payslips (finance/HR/admin see all).
        Route::get('my-payslips', [V1\PayslipController::class, 'mine'])->middleware($staffRoles);
        Route::get('payslips/{type}/{id}', [V1\PayslipController::class, 'show'])->whereIn('type', ['salary', 'commission'])->whereNumber('id')->middleware($staffRoles);
        Route::middleware('role:admin')->group(function () {
            Route::get('commission-settings', [V1\CommissionSettingsController::class, 'show']);
            Route::put('commission-settings', [V1\CommissionSettingsController::class, 'update']);
            Route::get('commission-tiers', [V1\CommissionTierController::class, 'index']);
            Route::post('commission-tiers', [V1\CommissionTierController::class, 'store']);
            Route::put('commission-tiers/{tier}', [V1\CommissionTierController::class, 'update']);
            Route::delete('commission-tiers/{tier}', [V1\CommissionTierController::class, 'destroy']);
        });

        // HR
        Route::get('staff', [V1\StaffController::class, 'index'])->middleware('role:admin|hr|branch_manager|finance');
        Route::get('staff/{staff}', [V1\StaffController::class, 'show'])->middleware($staffRoles);
        Route::post('staff', [V1\StaffController::class, 'store'])->middleware($hr);
        Route::put('staff/{staff}', [V1\StaffController::class, 'update'])->middleware($staffRoles);

        Route::middleware($hr)->group(function () {
            Route::get('contracts', [V1\ContractController::class, 'index']);
            Route::post('contracts', [V1\ContractController::class, 'store']);
            Route::put('contracts/{contract}', [V1\ContractController::class, 'update']);
            Route::post('contracts/{contract}/renew', [V1\ContractController::class, 'renew']);
            Route::get('contracts/{contract}/download', [V1\ContractController::class, 'download']);

            // Staff documents: the list HR requires from everyone, and who is missing what.
            Route::get('staff-documents', [V1\StaffDocumentController::class, 'index']);
            Route::get('staff-documents/{staff}', [V1\StaffDocumentController::class, 'show'])->whereNumber('staff');
            Route::post('staff-documents/{staff}/remind', [V1\StaffDocumentController::class, 'remind'])->whereNumber('staff');
            Route::post('staff-documents/{staff}/{type}', [V1\StaffDocumentController::class, 'upload'])->whereNumber('staff')->whereNumber('type');
            Route::post('staff-document-types', [V1\StaffDocumentController::class, 'storeType']);
            Route::post('staff-document-types/reorder', [V1\StaffDocumentController::class, 'reorder']);
            Route::put('staff-document-types/{type}', [V1\StaffDocumentController::class, 'updateType']);
            Route::delete('staff-document-types/{type}', [V1\StaffDocumentController::class, 'destroyType']);
            Route::post('staff/{staff}/photo', [V1\ProfilePhotoController::class, 'storeFor']);
            Route::delete('staff/{staff}/photo', [V1\ProfilePhotoController::class, 'destroyFor']);

            Route::get('onboarding', [V1\OnboardingController::class, 'index']);
            Route::post('onboarding', [V1\OnboardingController::class, 'store']);
            Route::put('onboarding-tasks/{task}', [V1\OnboardingController::class, 'updateTask']);
        });

        Route::get('leave-requests', [V1\LeaveController::class, 'index'])->middleware($staffRoles);
        Route::post('leave-requests', [V1\LeaveController::class, 'store'])->middleware($staffRoles);
        Route::post('leave-requests/{leaveRequest}/approve', [V1\LeaveController::class, 'approve'])->middleware('role:admin|hr|branch_manager');
        Route::post('leave-requests/{leaveRequest}/decline', [V1\LeaveController::class, 'decline'])->middleware('role:admin|hr|branch_manager');
        Route::get('leave-balances', [V1\LeaveController::class, 'balances'])->middleware('role:admin|hr|branch_manager');

        // Documents (scoped per role; landlord/tenant see only their own)
        Route::get('documents', [V1\DocumentController::class, 'index']);
        Route::post('documents', [V1\DocumentController::class, 'store'])->middleware($staffRoles);
        Route::get('documents/{document}/download', [V1\DocumentController::class, 'download']);
        Route::get('document-categories', [V1\DocumentController::class, 'categories'])->middleware($staffRoles);

        // Workspace: notifications, tasks, calendar, My Day, search, comments, targets, tools, comms
        Route::get('notifications', [V1\NotificationController::class, 'index']);
        Route::get('notifications/unread-count', [V1\NotificationController::class, 'unreadCount']);
        Route::post('notifications/read', [V1\NotificationController::class, 'markRead']);
        Route::middleware($staffRoles)->group(function () {
            Route::get('my-day', [V1\WorkspaceController::class, 'myDay']);
            Route::get('search', [V1\WorkspaceController::class, 'search']);
            Route::get('tasks', [V1\TaskController::class, 'index']);
            Route::post('tasks', [V1\TaskController::class, 'store']);
            Route::get('tasks/{task}', [V1\TaskController::class, 'show'])->whereNumber('task');
            Route::put('tasks/{task}', [V1\TaskController::class, 'update']);
            Route::post('tasks/{task}/toggle', [V1\TaskController::class, 'toggle']);
            Route::post('tasks/{task}/respond', [V1\TaskController::class, 'respond']);
            Route::post('tasks/{task}/updates', [V1\TaskController::class, 'comment']);
            Route::post('tasks/{task}/close', [V1\TaskController::class, 'close']);
            Route::post('tasks/{task}/send-back', [V1\TaskController::class, 'sendBack']);
            Route::post('tasks/{task}/reopen', [V1\TaskController::class, 'reopen']);
            Route::delete('tasks/{task}', [V1\TaskController::class, 'destroy']);
            Route::get('appointments', [V1\AppointmentController::class, 'index']);
            Route::post('appointments', [V1\AppointmentController::class, 'store']);
            Route::put('appointments/{appointment}', [V1\AppointmentController::class, 'update']);
            Route::delete('appointments/{appointment}', [V1\AppointmentController::class, 'destroy']);
            Route::get('calendar/feed-url', [V1\AppointmentController::class, 'feedUrl']);
            Route::get('message-templates', [V1\CommsController::class, 'templates']);
            Route::post('emails', [V1\CommsController::class, 'send']);
            Route::get('emails', [V1\CommsController::class, 'history']);
            Route::get('tools/rules', [V1\ToolsController::class, 'rules']);
            Route::get('my-staff-documents', [V1\StaffDocumentController::class, 'mine']);
            Route::post('my-staff-documents/{type}', [V1\StaffDocumentController::class, 'uploadMine'])->whereNumber('type');
            // Digital business cards: everyone edits their own (cards/me); admins anyone's (cards/{staffId}).
            Route::get('cards', [V1\AgentCardController::class, 'index'])->middleware('role:admin');
            Route::put('cards-company', [V1\AgentCardController::class, 'updateCompany'])->middleware('role:admin');
            Route::get('cards/{who}', [V1\AgentCardController::class, 'show'])->where('who', 'me|[0-9]+');
            Route::put('cards/{who}', [V1\AgentCardController::class, 'update'])->where('who', 'me|[0-9]+');
            Route::post('cards/{who}/photo', [V1\AgentCardController::class, 'photo'])->where('who', 'me|[0-9]+');
            Route::delete('cards/{who}/photo', [V1\AgentCardController::class, 'deletePhoto'])->where('who', 'me|[0-9]+');
            Route::get('listings/{listing}', [V1\ToolsController::class, 'listing']);
            Route::get('cma', [V1\ToolsController::class, 'cma']);
        });
        // Property Insights: everyone on staff can research and share; data sources are admin-only.
        Route::prefix('insights')->middleware($staffRoles)->group(function () {
            Route::get('/', [V1\InsightsController::class, 'overview']);
            Route::get('search', [V1\InsightsController::class, 'search'])->middleware('throttle:90,1');
            Route::post('locate', [V1\InsightsController::class, 'locate'])->middleware('throttle:30,1');
            Route::get('properties/{property}', [V1\InsightsController::class, 'property'])->whereNumber('property');
            Route::put('properties/{property}', [V1\InsightsController::class, 'updateProperty'])->whereNumber('property');
            Route::post('properties/{property}/deeds', [V1\InsightsController::class, 'deeds'])->whereNumber('property')->middleware('throttle:20,1');
            Route::post('properties/{property}/loom', [V1\InsightsController::class, 'loom'])->whereNumber('property')->middleware('throttle:20,1');
            Route::get('properties/{property}/loom-report', [V1\InsightsController::class, 'loomReport'])->whereNumber('property')->middleware('throttle:20,1');
            Route::post('properties/{property}/condition', [V1\InsightsController::class, 'condition'])->whereNumber('property')->middleware('throttle:10,1');
            Route::post('properties/{property}/afrigis', [V1\InsightsController::class, 'afrigis'])->whereNumber('property')->middleware('throttle:20,1');
            Route::get('properties/{property}/diagrams', [V1\InsightsController::class, 'diagrams'])->whereNumber('property')->middleware('throttle:20,1');
            Route::get('diagram', [V1\InsightsController::class, 'diagram'])->middleware('throttle:60,1');
            Route::post('owner-search', [V1\InsightsController::class, 'ownerSearch'])->middleware(['role:admin|branch_manager|agent', 'throttle:10,1']);
            Route::get('area', [V1\InsightsController::class, 'area']);
            Route::get('schemes/{scheme}', [V1\InsightsController::class, 'scheme'])->whereNumber('scheme');
            Route::get('market', [V1\InsightsController::class, 'market']);
            Route::post('valuation', [V1\InsightsController::class, 'valuation']);
            Route::get('map', [V1\InsightsController::class, 'map']);
            Route::get('prospects', [V1\InsightsController::class, 'prospects']);
            Route::get('reports', [V1\InsightsController::class, 'reportsIndex']);
            Route::post('reports', [V1\InsightsController::class, 'storeReport'])->middleware('throttle:30,1');
            Route::delete('reports/{report}', [V1\InsightsController::class, 'destroyReport'])->whereNumber('report');
            Route::get('watches', [V1\InsightsController::class, 'watches']);
            Route::post('watches', [V1\InsightsController::class, 'storeWatch']);
            Route::put('watches/{watch}', [V1\InsightsController::class, 'updateWatch'])->whereNumber('watch');
            Route::delete('watches/{watch}', [V1\InsightsController::class, 'destroyWatch'])->whereNumber('watch');
            Route::middleware('role:admin')->group(function () {
                Route::get('sources', [V1\InsightsSourcesController::class, 'index']);
                Route::put('sources/{key}', [V1\InsightsSourcesController::class, 'update'])->where('key', '[a-z_]+');
                Route::post('sources/{key}/test', [V1\InsightsSourcesController::class, 'test'])->where('key', '[a-z_]+')->middleware('throttle:20,1');
                Route::post('imports', [V1\InsightsSourcesController::class, 'import']);
                Route::post('sources/loom/explore', [V1\InsightsSourcesController::class, 'exploreLoom'])->middleware('throttle:30,1');
                Route::post('sources/afrigis/explore', [V1\InsightsSourcesController::class, 'exploreAfrigis'])->middleware('throttle:30,1');
            });
        });
        Route::middleware($sales)->group(function () {
            Route::get('deals/{deal}/comments', [V1\WorkspaceController::class, 'comments']);
            Route::post('deals/{deal}/comments', [V1\WorkspaceController::class, 'addComment']);
            Route::get('targets', [V1\WorkspaceController::class, 'targets']);
            Route::post('leads/import', [V1\LeadController::class, 'import']);
            Route::post('listings/import', [V1\ToolsController::class, 'importListings']);

            // Property condition reports (incoming / outgoing inspections)
            Route::get('inspections/template', [V1\InspectionController::class, 'template']);
            Route::get('inspections', [V1\InspectionController::class, 'index']);
            Route::post('inspections', [V1\InspectionController::class, 'store']);
            Route::get('inspections/{id}', [V1\InspectionController::class, 'show'])->whereNumber('id');
            Route::put('inspections/{id}', [V1\InspectionController::class, 'update'])->whereNumber('id');
            Route::delete('inspections/{id}', [V1\InspectionController::class, 'destroy'])->whereNumber('id');
            Route::post('inspections/{id}/media', [V1\InspectionController::class, 'upload'])->whereNumber('id');
            Route::delete('inspections/{id}/media/{media}', [V1\InspectionController::class, 'deleteMedia'])->whereNumber('id');
            Route::post('inspections/{id}/sign', [V1\InspectionController::class, 'sign'])->whereNumber('id');
            Route::post('inspections/{id}/complete', [V1\InspectionController::class, 'complete'])->whereNumber('id');
            Route::post('inspections/{id}/reopen', [V1\InspectionController::class, 'reopen'])->whereNumber('id');
        });
        Route::put('targets', [V1\WorkspaceController::class, 'saveTarget'])->middleware('role:admin|branch_manager');
        Route::middleware('role:admin')->group(function () {
            Route::get('audit', [V1\AuditController::class, 'index']);
            Route::get('audit/logins', [V1\AuditController::class, 'logins']);
        });

        // Records hub (SharePoint-style folders, versions, metadata)
        Route::prefix('records')->middleware('role:admin|branch_manager|hr|finance|agent')->group(function () {
            Route::get('folders', [V1\RecordsController::class, 'folders']);
            Route::get('documents', [V1\RecordsController::class, 'index']);
            Route::get('documents/{document}', [V1\RecordsController::class, 'show']);
            Route::get('documents/{document}/view', [V1\RecordsController::class, 'view']);
            Route::get('versions/{version}/view', [V1\RecordsController::class, 'viewVersion']);
            Route::get('versions/{version}/download', [V1\RecordsController::class, 'downloadVersion']);
            // Agents may replace a deal or rental document from that deal or rental (checked in the controller).
            Route::post('documents/{document}/versions', [V1\RecordsController::class, 'newVersion']);
            // Agents can look at records but not add or change them.
            Route::middleware('role:admin|branch_manager|hr|finance')->group(function () {
                Route::post('documents', [V1\RecordsController::class, 'store']);
                Route::put('documents/{document}', [V1\RecordsController::class, 'update']);
                Route::post('versions/{version}/restore', [V1\RecordsController::class, 'restore']);
            });
            Route::middleware('role:admin')->group(function () {
                Route::post('folders', [V1\RecordsController::class, 'storeFolder']);
                Route::put('folders/{folder}', [V1\RecordsController::class, 'updateFolder']);
                Route::delete('folders/{folder}', [V1\RecordsController::class, 'destroyFolder']);
            });
        });

        Route::get('document-templates', [V1\TemplateController::class, 'index'])->middleware($staffRoles);
        Route::get('document-templates/{template}/download', [V1\TemplateController::class, 'download'])->middleware($staffRoles);
        Route::post('document-templates', [V1\TemplateController::class, 'store'])->middleware('role:admin');
        Route::post('document-templates/{template}/new-version', [V1\TemplateController::class, 'newVersion'])->middleware('role:admin');
        Route::put('document-templates/{template}', [V1\TemplateController::class, 'update'])->middleware('role:admin');
        Route::delete('document-templates/{template}', [V1\TemplateController::class, 'destroy'])->middleware('role:admin');

        Route::middleware($sales)->group(function () {
            Route::get('upload-links', [V1\UploadLinkController::class, 'index']);
            Route::post('upload-links', [V1\UploadLinkController::class, 'store']);
            Route::get('upload-links/{link}/items', [V1\UploadLinkController::class, 'items'])->whereNumber('link');
            Route::post('upload-links/{link}/file', [V1\UploadLinkController::class, 'file'])->whereNumber('link');
            Route::post('upload-links/{link}/resend', [V1\UploadLinkController::class, 'resend'])->whereNumber('link');
        });

        Route::get('retention/summary', [V1\RetentionController::class, 'summary'])->middleware('role:admin');
        Route::get('retention/expiring', [V1\RetentionController::class, 'expiring'])->middleware('role:admin');

        // Training
        Route::get('courses', [V1\CourseController::class, 'index'])->middleware($staffRoles);
        Route::get('courses/{course}', [V1\CourseController::class, 'show'])->middleware($staffRoles);
        Route::post('courses', [V1\CourseController::class, 'store'])->middleware($hr);
        Route::put('courses/{course}', [V1\CourseController::class, 'update'])->middleware($hr);
        Route::put('lessons/{lesson}/complete', [V1\CourseController::class, 'completeLesson'])->middleware($staffRoles);
        Route::middleware('role:admin|hr')->group(function () {
            Route::get('certifications', [V1\CertificationController::class, 'index']);
            Route::put('certifications/{staff}', [V1\CertificationController::class, 'update']);
            Route::post('certificates', [V1\CertificationController::class, 'store']);
            Route::post('certificates/{certificate}', [V1\CertificationController::class, 'updateCertificate']); // multipart (file) — POST
            Route::delete('certificates/{certificate}', [V1\CertificationController::class, 'destroy']);
            Route::get('certificates/{certificate}/download', [V1\CertificationController::class, 'download']);
        });

        // Finance / accounting (agency books — trust accounts stay in PayProp)
        Route::prefix('finance')->middleware('role:admin|finance')->group(function () {
            Route::get('dashboard', [V1\Finance\FinanceController::class, 'dashboard']);
            Route::get('dashboard/charts', [V1\Finance\FinanceController::class, 'charts']);
            Route::get('settings', [V1\Finance\FinanceController::class, 'settings']);
            Route::put('settings', [V1\Finance\FinanceController::class, 'updateSettings']);

            Route::get('accounts', [V1\Finance\AccountController::class, 'index']);
            Route::post('accounts', [V1\Finance\AccountController::class, 'store']);
            Route::put('accounts/{account}', [V1\Finance\AccountController::class, 'update']);
            Route::get('tax-rates', [V1\Finance\AccountController::class, 'taxRates']);
            Route::get('contacts', [V1\Finance\AccountController::class, 'contacts']);
            Route::post('contacts', [V1\Finance\AccountController::class, 'storeContact']);
            Route::put('contacts/{contact}', [V1\Finance\AccountController::class, 'updateContact']);

            Route::get('journals', [V1\Finance\JournalController::class, 'index']);
            Route::post('journals', [V1\Finance\JournalController::class, 'store']);
            Route::get('journals/{journal}', [V1\Finance\JournalController::class, 'show']);
            Route::post('journals/{journal}/void', [V1\Finance\JournalController::class, 'void']);
            Route::post('journals/{journal}/reverse', [V1\Finance\JournalController::class, 'reverse']);

            Route::prefix('{kind}')->where(['kind' => 'invoices|bills'])->group(function () {
                Route::get('/', [V1\Finance\DocumentController::class, 'index']);
                Route::post('/', [V1\Finance\DocumentController::class, 'store']);
                Route::get('{id}', [V1\Finance\DocumentController::class, 'show'])->whereNumber('id');
                Route::put('{id}', [V1\Finance\DocumentController::class, 'update'])->whereNumber('id');
                Route::post('{id}/approve', [V1\Finance\DocumentController::class, 'approve'])->whereNumber('id');
                Route::post('{id}/void', [V1\Finance\DocumentController::class, 'void'])->whereNumber('id');
            });

            Route::get('payments', [V1\Finance\PaymentController::class, 'index']);
            Route::post('payments', [V1\Finance\PaymentController::class, 'store']);
            Route::get('payments/{payment}', [V1\Finance\PaymentController::class, 'show'])->whereNumber('payment');
            Route::put('payments/{payment}', [V1\Finance\PaymentController::class, 'update'])->whereNumber('payment');
            Route::post('payments/{payment}/void', [V1\Finance\PaymentController::class, 'void']);

            Route::get('bank-accounts', [V1\Finance\BankController::class, 'accounts']);
            Route::get('bank-transactions', [V1\Finance\BankController::class, 'transactions']);
            Route::post('bank-transactions/import', [V1\Finance\BankController::class, 'import']);
            Route::get('bank-transactions/{transaction}/suggestions', [V1\Finance\BankController::class, 'suggestions']);
            Route::post('bank-transactions/{transaction}/match', [V1\Finance\BankController::class, 'match']);
            Route::post('bank-transactions/{transaction}/create', [V1\Finance\BankController::class, 'create']);
            Route::post('bank-transactions/{transaction}/unmatch', [V1\Finance\BankController::class, 'unmatch']);
            Route::post('bank-transactions/{transaction}/ignore', [V1\Finance\BankController::class, 'ignore']);
            Route::get('reconciliations', [V1\Finance\BankController::class, 'reconciliations']);
            Route::post('reconciliations', [V1\Finance\BankController::class, 'reconcile']);

            Route::get('reports/budget-vs-actual', [V1\Finance\ExtrasController::class, 'budgetVsActual']);
            Route::get('reports/{report}', [V1\Finance\ReportController::class, 'show']);
            Route::post('invoices/{id}/email', [V1\CommsController::class, 'emailInvoice'])->whereNumber('id');
            Route::get('recurring', [V1\Finance\ExtrasController::class, 'recurring']);
            Route::post('recurring', [V1\Finance\ExtrasController::class, 'saveRecurring']);
            Route::put('recurring/{recurring}', [V1\Finance\ExtrasController::class, 'saveRecurring']);
            Route::delete('recurring/{recurring}', [V1\Finance\ExtrasController::class, 'deleteRecurring']);
            Route::get('budgets', [V1\Finance\ExtrasController::class, 'budgets']);
            Route::put('budgets', [V1\Finance\ExtrasController::class, 'saveBudget']);
            Route::post('payments/{payment}/receipt', [V1\Finance\ExtrasController::class, 'attachReceipt']);

            Route::get('payroll/employees', [V1\Finance\PayrollController::class, 'employees']);
            Route::put('payroll/employees/{staff}', [V1\Finance\PayrollController::class, 'saveProfile']);
            Route::get('payroll/tax-tables', [V1\Finance\PayrollController::class, 'taxTables']);
            Route::post('payroll/tax-tables', [V1\Finance\PayrollController::class, 'saveTaxTable']);
            Route::put('payroll/tax-tables/{table}', [V1\Finance\PayrollController::class, 'saveTaxTable']);
            Route::get('payroll/runs', [V1\Finance\PayrollController::class, 'runs']);
            Route::post('payroll/runs', [V1\Finance\PayrollController::class, 'calculate']);
            Route::get('payroll/runs/{run}', [V1\Finance\PayrollController::class, 'showRun']);
            Route::post('payroll/runs/{run}/finalise', [V1\Finance\PayrollController::class, 'finalise']);
            Route::get('payroll/payslips/{payslip}', [V1\Finance\PayrollController::class, 'payslip']);
        });

        // System
        Route::middleware('role:admin')->group(function () {
            // SaaS billing (404 on the single-company CRM)
            Route::get('getting-started', [\App\Platform\Http\Controllers\GettingStartedController::class, 'show']);
            Route::get('billing', [\App\Platform\Http\Controllers\BillingController::class, 'show']);
            Route::post('billing/checkout', [\App\Platform\Http\Controllers\BillingController::class, 'checkout']);
            Route::post('billing/plan', [\App\Platform\Http\Controllers\BillingController::class, 'plan']);
            Route::post('billing/cancel', [\App\Platform\Http\Controllers\BillingController::class, 'cancel']);
            Route::get('billing/invoices/{id}', [\App\Platform\Http\Controllers\BillingController::class, 'invoice'])->whereNumber('id');
            // Developers: API keys and webhooks ("api" module)
            // POPIA centre
            Route::get('popia', [V1\PopiaController::class, 'index']);
            Route::put('popia/officer', [V1\PopiaController::class, 'officer']);
            Route::post('popia/requests', [V1\PopiaController::class, 'storeRequest']);
            Route::put('popia/requests/{id}', [V1\PopiaController::class, 'updateRequest'])->whereNumber('id');
            Route::post('popia/breaches', [V1\PopiaController::class, 'storeBreach']);
            Route::put('popia/breaches/{id}', [V1\PopiaController::class, 'updateBreach'])->whereNumber('id');
            Route::get('popia/subject', [V1\PopiaController::class, 'subject']);
            Route::get('developer', [V1\DeveloperController::class, 'index']);
            Route::post('developer/keys', [V1\DeveloperController::class, 'createKey']);
            Route::delete('developer/keys/{id}', [V1\DeveloperController::class, 'revokeKey'])->whereNumber('id');
            Route::post('developer/webhooks', [V1\DeveloperController::class, 'createHook']);
            Route::put('developer/webhooks/{id}', [V1\DeveloperController::class, 'updateHook'])->whereNumber('id');
            Route::delete('developer/webhooks/{id}', [V1\DeveloperController::class, 'deleteHook'])->whereNumber('id');
            Route::post('developer/webhooks/{id}/test', [V1\DeveloperController::class, 'testHook'])->whereNumber('id');
            Route::get('users', [V1\UserController::class, 'index']);
            // Lead routing rules (automation module)
            Route::get('automations/lead-routing', [V1\LeadRoutingController::class, 'index']);
            Route::post('automations/lead-routing', [V1\LeadRoutingController::class, 'store']);
            Route::put('automations/lead-routing/{rule}', [V1\LeadRoutingController::class, 'update']);
            Route::delete('automations/lead-routing/{rule}', [V1\LeadRoutingController::class, 'destroy']);
            Route::post('users/invite', [V1\UserController::class, 'invite']);
            Route::put('users/{user}/role', [V1\UserController::class, 'updateRole']);
            Route::put('settings', [V1\SettingsController::class, 'update']);
            Route::put('settings/branding', [V1\BrandingController::class, 'update']);
            Route::post('settings/login-image', [V1\BrandingController::class, 'uploadImage']);
            Route::delete('settings/login-image', [V1\BrandingController::class, 'deleteImage']);
            Route::post('settings/brand-files/{kind}', [V1\BrandingController::class, 'uploadFile']);
            Route::delete('settings/brand-files/{kind}', [V1\BrandingController::class, 'deleteFile']);
        });
        Route::get('settings', [V1\SettingsController::class, 'show']);
        Route::get('branches', [V1\SettingsController::class, 'branches']);
    });
});
