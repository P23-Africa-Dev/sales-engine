<?php

use App\Http\Controllers\Api\V1\Admin\AdminAuthController;
use App\Http\Controllers\Api\V1\Admin\AdminCrmController;
use App\Http\Controllers\Api\V1\Admin\AdminEngineHealthController;
use App\Http\Controllers\Api\V1\Admin\AdminOrganizationController;
use App\Http\Controllers\Api\V1\Admin\AdminOutreachController;
use App\Http\Controllers\Api\V1\Admin\AdminSmartLeadsController;
use App\Http\Controllers\Api\V1\Admin\AdminSocialListeningController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\CallController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\CountryController;
use App\Http\Controllers\Api\V1\CrmController;
use App\Http\Controllers\Api\V1\DiscoveryController;
use App\Http\Controllers\Api\V1\GeoController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\IcpProfileController;
use App\Http\Controllers\Api\V1\InfobipSmsWebhookController;
use App\Http\Controllers\Api\V1\InfobipVoiceWebhookController;
use App\Http\Controllers\Api\V1\InfobipWhatsAppWebhookController;
use App\Http\Controllers\Api\V1\IntegrationController;
use App\Http\Controllers\Api\V1\LeadFeedbackController;
use App\Http\Controllers\Api\V1\LeadSyncController;
use App\Http\Controllers\Api\V1\MetricsController;
use App\Http\Controllers\Api\V1\NativeCrmController;
use App\Http\Controllers\Api\V1\NativeCrmEmailController;
use App\Http\Controllers\Api\V1\OpportunityController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\OrganizationMemberController;
use App\Http\Controllers\Api\V1\OutreachController;
use App\Http\Controllers\Api\V1\OutreachDashboardController;
use App\Http\Controllers\Api\V1\OutreachDomainController;
use App\Http\Controllers\Api\V1\OutreachInboxController;
use App\Http\Controllers\Api\V1\OutreachSenderController;
use App\Http\Controllers\Api\V1\OutreachSetupRequestController;
use App\Http\Controllers\Api\V1\RecentActivityController;
use App\Http\Controllers\Api\V1\ReminderController;
use App\Http\Controllers\Api\V1\SendGridInboundController;
use App\Http\Controllers\Api\V1\SendGridWebhookController;
use App\Http\Controllers\Api\V1\SignalTypeController;
use App\Http\Controllers\Api\V1\SocialListeningController;
use App\Http\Controllers\Api\V1\UsageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sales Engine API Routes (/api/v1)
|--------------------------------------------------------------------------
*/

Route::get('/health', HealthController::class);

// Public: SendGrid posts delivery/open/click/bounce events here. Verified via
// ECDSA signature inside the controller, not session/token auth.
Route::post('/webhooks/sendgrid', [SendGridWebhookController::class, 'handle']);
Route::post('/webhooks/sendgrid/inbound', [SendGridInboundController::class, 'handle']);
Route::post('/webhooks/infobip/sms', [InfobipSmsWebhookController::class, 'handle']);
Route::post('/webhooks/infobip/whatsapp', [InfobipWhatsAppWebhookController::class, 'handle']);
Route::post('/webhooks/infobip/voice', [InfobipVoiceWebhookController::class, 'handle']);

Route::get('/countries', [CountryController::class, 'index']);

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/factory23/join', [AuthController::class, 'factory23Join']);
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:5,1');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'validateToken']);
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1');
    Route::post('/verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:10,1');
    Route::post('/resend-otp', [AuthController::class, 'resendOtp'])->middleware('throttle:3,10');
    Route::post('/factory23/exchange', [AuthController::class, 'factory23Exchange']);
    Route::post('/factory23/provision', [AuthController::class, 'factory23Provision']);
    Route::post('/factory23/login-link', [AuthController::class, 'factory23LoginLink']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me'])->middleware('org.resolve');
        Route::patch('/me', [AuthController::class, 'updateMe']);
        Route::put('/password', [AuthController::class, 'updatePassword']);
    });
});

Route::post('/invitations/preview', [OrganizationMemberController::class, 'previewInvitation'])->middleware('throttle:20,1');
Route::post('/invitations/accept', [OrganizationMemberController::class, 'acceptInvitation'])->middleware('throttle:10,1');

Route::middleware(['auth:sanctum', 'org.resolve'])->group(function () {
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::post('/organizations', [OrganizationController::class, 'store']);
    Route::get('/organizations/current', [OrganizationController::class, 'current']);
    Route::patch('/organizations/current', [OrganizationController::class, 'update']);
    Route::get('/organizations/current/members', [OrganizationMemberController::class, 'index']);
    Route::patch('/organizations/current/members/{userId}', [OrganizationMemberController::class, 'update']);
    Route::delete('/organizations/current/members/{userId}', [OrganizationMemberController::class, 'destroy']);
    Route::get('/organizations/current/invitations', [OrganizationMemberController::class, 'invitations']);
    Route::post('/organizations/current/invitations', [OrganizationMemberController::class, 'invite']);
    Route::delete('/organizations/current/invitations/{id}', [OrganizationMemberController::class, 'revokeInvitation']);
    Route::post('/organizations/current/invitations/{id}/resend', [OrganizationMemberController::class, 'resendInvitation']);

    Route::get('/signal-types', [SignalTypeController::class, 'index']);
    Route::get('/signal-types/manage', [SignalTypeController::class, 'manage']);
    Route::post('/signal-types', [SignalTypeController::class, 'store']);
    Route::put('/signal-types/{key}', [SignalTypeController::class, 'update']);
    Route::delete('/signal-types/{key}', [SignalTypeController::class, 'destroy']);
    Route::get('/geo/places', [GeoController::class, 'places']);
    Route::post('/icp-profiles/suggest-search-brief', [IcpProfileController::class, 'suggestSearchBrief'])
        ->middleware('throttle:20,1');
    Route::get('/icp-profiles/options', [IcpProfileController::class, 'options']);
    Route::get('/icp-profiles/active', [IcpProfileController::class, 'active']);
    Route::get('/icp-profiles', [IcpProfileController::class, 'index']);
    Route::post('/icp-profiles', [IcpProfileController::class, 'store']);
    Route::get('/icp-profiles/{id}', [IcpProfileController::class, 'show']);
    Route::patch('/icp-profiles/{id}', [IcpProfileController::class, 'update']);
    Route::delete('/icp-profiles/{id}', [IcpProfileController::class, 'destroy']);
    Route::post('/icp-profiles/{id}/activate', [IcpProfileController::class, 'activate']);
    Route::post('/icp-profiles/{id}/duplicate', [IcpProfileController::class, 'duplicate']);

    Route::post('/chat/sessions', [ChatController::class, 'storeSession']);
    Route::get('/chat/sessions/current', [ChatController::class, 'currentSession']);
    Route::get('/chat/sessions/{id}/messages', [ChatController::class, 'messages']);
    Route::delete('/chat/sessions/{id}/messages', [ChatController::class, 'clearMessages']);
    Route::post('/chat/sessions/{id}/messages', [ChatController::class, 'postMessage'])
        ->middleware('throttle:30,1');
    Route::post('/chat/messages/{id}/feedback', [ChatController::class, 'feedback']);

    Route::post('/discovery/runs', [DiscoveryController::class, 'store'])
        ->middleware('throttle:20,1');
    Route::get('/discovery/runs/{id}', [DiscoveryController::class, 'show']);
    Route::post('/discovery/runs/{id}/cancel', [DiscoveryController::class, 'cancel'])
        ->middleware('throttle:30,1');

    Route::get('/companies', [CompanyController::class, 'index']);
    Route::get('/companies/{id}', [CompanyController::class, 'show']);
    Route::get('/leads', [CompanyController::class, 'leads']);
    Route::post('/leads/feedback', [LeadFeedbackController::class, 'storeMany']);
    Route::post('/leads/{id}/feedback', [LeadFeedbackController::class, 'store']);
    Route::post('/leads/{id}/sync-to-crm', [LeadSyncController::class, 'syncToCrm']);
    Route::post('/leads/sync-to-crm', [LeadSyncController::class, 'syncBatch']);

    Route::get('/metrics', [MetricsController::class, 'index']);
    Route::get('/metrics/trend', [MetricsController::class, 'trend']);
    Route::get('/usage', [UsageController::class, 'show']);
    Route::get('/dashboard', [MetricsController::class, 'index']);
    Route::get('/outreach/recent', [OutreachController::class, 'recent']);
    Route::post('/outreach/draft', [OutreachController::class, 'draft']);
    Route::get('/outreach/activities/{id}', [OutreachController::class, 'show']);
    Route::post('/outreach/activities/{id}/regenerate', [OutreachController::class, 'regenerate']);
    Route::post('/outreach/activities/{id}/send', [OutreachController::class, 'sendActivity']);
    Route::delete('/outreach/activities/{id}', [OutreachController::class, 'destroy']);
    Route::get('/outreach/sender-settings', [OutreachSenderController::class, 'show']);
    Route::put('/outreach/sender-settings', [OutreachSenderController::class, 'update']);
    Route::get('/outreach/domain', [OutreachDomainController::class, 'show']);
    Route::post('/outreach/domain', [OutreachDomainController::class, 'authenticate']);
    Route::post('/outreach/domain/verify', [OutreachDomainController::class, 'verify']);
    Route::post('/outreach/domain/integrity-recheck', [OutreachDomainController::class, 'recheckIntegrity']);
    Route::delete('/outreach/domain', [OutreachDomainController::class, 'destroy']);

    Route::get('/outreach/inboxes', [OutreachInboxController::class, 'index']);
    Route::post('/outreach/inboxes', [OutreachInboxController::class, 'store']);
    Route::post('/outreach/inboxes/{id}/confirm', [OutreachInboxController::class, 'confirm']);
    Route::post('/outreach/inboxes/{id}/resend', [OutreachInboxController::class, 'resend']);
    Route::post('/outreach/inboxes/{id}/default', [OutreachInboxController::class, 'setDefault']);
    Route::delete('/outreach/inboxes/{id}', [OutreachInboxController::class, 'destroy']);

    Route::get('/outreach/setup-request', [OutreachSetupRequestController::class, 'show']);
    Route::post('/outreach/setup-request', [OutreachSetupRequestController::class, 'store']);

    Route::get('/opportunities', [OpportunityController::class, 'index']);
    Route::get('/opportunities/export', [OpportunityController::class, 'export'])->middleware('throttle:10,1');
    // On-demand "last 30 days" brief (2 searches + 1 AI call, cached a week).
    Route::get('/opportunities/{id}/recent-activity', [RecentActivityController::class, 'forOpportunity'])->whereNumber('id')->middleware('throttle:30,1');
    Route::get('/leads/{id}/recent-activity', [RecentActivityController::class, 'forLead'])->whereNumber('id')->middleware('throttle:30,1');
    Route::get('/social-listening/signals', [SocialListeningController::class, 'indexSignals']);
    Route::get('/social-listening/filters', [SocialListeningController::class, 'filters']);
    Route::get('/social-listening/signals/{id}', [SocialListeningController::class, 'showSignal']);
    Route::get('/social-listening/metrics', [SocialListeningController::class, 'metrics']);
    Route::get('/social-listening/settings', [SocialListeningController::class, 'showSettings']);
    Route::put('/social-listening/settings', [SocialListeningController::class, 'updateSettings']);
    Route::post('/social-listening/runs', [SocialListeningController::class, 'storeRun'])
        ->middleware('throttle:10,60');
    Route::post('/social-listening/runs/bootstrap', [SocialListeningController::class, 'bootstrapRun'])
        ->middleware('throttle:10,60');
    Route::get('/social-listening/runs/{id}', [SocialListeningController::class, 'showRun']);
    Route::post('/social-listening/signals/{id}/outreach', [SocialListeningController::class, 'createOutreach']);
    Route::post('/social-listening/signals/{id}/reminder', [SocialListeningController::class, 'setReminder']);
    Route::post('/social-listening/signals/{id}/sync-to-crm', [SocialListeningController::class, 'syncToCrm']);
    Route::post('/social-listening/signals/{id}/dismiss', [SocialListeningController::class, 'dismiss']);

    Route::get('/outreach/dashboard', [OutreachDashboardController::class, 'dashboard']);
    Route::get('/outreach/activities', [OutreachDashboardController::class, 'index']);
    Route::get('/reminders', [ReminderController::class, 'index']);
    Route::patch('/reminders/{id}', [ReminderController::class, 'update']);
    Route::delete('/reminders/{id}', [ReminderController::class, 'destroy']);
    Route::post('/calls', [CallController::class, 'store']);
    Route::prefix('crm')->group(function () {
        Route::get('/discovery-pending', [NativeCrmController::class, 'pending']);
        Route::get('/pipelines', [NativeCrmController::class, 'pipelines']);
        Route::post('/pipelines', [NativeCrmController::class, 'storePipeline']);
        Route::patch('/pipelines/{id}', [NativeCrmController::class, 'updatePipeline']);
        Route::post('/pipelines/{id}/delete', [NativeCrmController::class, 'deletePipeline']);
        Route::post('/pipelines/{id}/set-default', [NativeCrmController::class, 'setDefault']);
        Route::get('/preferences', [NativeCrmController::class, 'preferences']);
        Route::put('/preferences/preferred-pipeline', [NativeCrmController::class, 'setPreference']);
        Route::get('/labels', [NativeCrmController::class, 'labels']);
        Route::post('/labels', [NativeCrmController::class, 'storeLabel']);
        Route::post('/labels/reorder', [NativeCrmController::class, 'reorderLabels']);
        Route::patch('/labels/{id}', [NativeCrmController::class, 'updateLabel']);
        Route::post('/labels/{id}/delete', [NativeCrmController::class, 'deleteLabel']);
        Route::get('/assignees', [NativeCrmController::class, 'assignees']);
        Route::get('/leads', [NativeCrmController::class, 'index']);
        Route::post('/leads', [NativeCrmController::class, 'store']);
        Route::get('/leads/pipeline', [NativeCrmController::class, 'pipeline']);
        Route::get('/leads/analytics', [NativeCrmController::class, 'analytics']);
        Route::get('/leads/agent-uploads-overview', [NativeCrmController::class, 'uploads']);
        Route::post('/leads/from-discovery', [NativeCrmController::class, 'saveDiscovery'])->middleware('throttle:30,1');
        Route::post('/leads/from-social-signal', [NativeCrmController::class, 'saveSignals'])->middleware('throttle:30,1');
        Route::post('/leads/import/preview', [NativeCrmController::class, 'importPreview']);
        Route::post('/leads/import', [NativeCrmController::class, 'import']);
        Route::get('/leads/export', [NativeCrmController::class, 'export']);
        Route::get('/leads/{id}/emails', [NativeCrmEmailController::class, 'index']);
        Route::post('/leads/{id}/emails', [NativeCrmEmailController::class, 'store'])->middleware('throttle:20,1');
        Route::get('/leads/{id}', [NativeCrmController::class, 'show']);
        Route::patch('/leads/{id}/native', [NativeCrmController::class, 'update']);
        Route::delete('/leads/{id}', [NativeCrmController::class, 'destroy']);
        Route::post('/leads/{id}/notes', [NativeCrmController::class, 'note']);
        Route::post('/leads/{id}/activities', [NativeCrmController::class, 'activity']);
    });

    Route::get('/crm/pipeline', [CrmController::class, 'pipeline']);
    Route::patch('/crm/leads/{id}', [CrmController::class, 'updateLead']);

    Route::get('/integrations/factory23/status', [IntegrationController::class, 'factory23Status']);
    Route::post('/integrations/factory23/ensure', [IntegrationController::class, 'ensureFactory23CrmLink']);
    Route::post('/integrations/factory23/crm-sync', [IntegrationController::class, 'factory23CrmSync']);
});

/*
|--------------------------------------------------------------------------
| Platform admin API
|--------------------------------------------------------------------------
*/
Route::prefix('admin')->group(function () {
    Route::post('/auth/login', [AdminAuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'admin.auth'])->group(function () {
        Route::post('/auth/logout', [AdminAuthController::class, 'logout']);
        Route::get('/auth/me', [AdminAuthController::class, 'me']);

        Route::get('/organizations', [AdminOrganizationController::class, 'index']);
        Route::post('/organizations', [AdminOrganizationController::class, 'store']);
        Route::get('/organizations/{organization}', [AdminOrganizationController::class, 'show']);
        Route::patch('/organizations/{organization}', [AdminOrganizationController::class, 'update']);

        // Phase 2 — Outreach
        Route::get('/outreach/dashboard', [AdminOutreachController::class, 'dashboard']);
        Route::get('/outreach/organizations', [AdminOutreachController::class, 'organizations']);
        Route::get('/outreach/activities', [AdminOutreachController::class, 'activities']);
        Route::get('/organizations/{organization}/timeline', [AdminOutreachController::class, 'timeline']);
        Route::post('/organizations/{organization}/admin-notes', [AdminOutreachController::class, 'storeNote']);

        // Phase 3 — Smart Leads
        Route::get('/organizations/{organization}/leads', [AdminSmartLeadsController::class, 'index']);
        Route::get('/organizations/{organization}/smart-leads/analytics', [AdminSmartLeadsController::class, 'analytics']);
        Route::post('/leads/prepare-outreach', [AdminSmartLeadsController::class, 'prepareOutreach'])
            ->middleware('throttle:30,1');
        Route::get('/leads/{lead}', [AdminSmartLeadsController::class, 'show']);
        Route::post('/leads/{lead}/notes', [AdminSmartLeadsController::class, 'storeNote'])
            ->middleware('throttle:60,1');

        // Phase 4 — Social Listening
        Route::get('/engine-health', [AdminEngineHealthController::class, 'show']);
        Route::get('/social-listening/overview', [AdminSocialListeningController::class, 'overview']);
        Route::get('/social-listening/signals/export', [AdminSocialListeningController::class, 'export'])
            ->middleware('throttle:10,1');
        Route::get('/social-listening/signals', [AdminSocialListeningController::class, 'signals']);
        Route::post('/social-listening/signals/review', [AdminSocialListeningController::class, 'review'])
            ->middleware('throttle:30,1');
        Route::get('/social-listening/runs', [AdminSocialListeningController::class, 'runs']);
        Route::post('/social-listening/runs/{run}/retry', [AdminSocialListeningController::class, 'retryRun'])
            ->middleware('throttle:20,1');
        Route::get('/organizations/{organization}/social-listening/settings', [AdminSocialListeningController::class, 'showSettings']);
        Route::patch('/organizations/{organization}/social-listening/settings', [AdminSocialListeningController::class, 'updateSettings']);
        Route::post('/organizations/{organization}/social-listening/pause', [AdminSocialListeningController::class, 'pause'])
            ->middleware('throttle:20,1');
        Route::post('/organizations/{organization}/social-listening/resume', [AdminSocialListeningController::class, 'resume'])
            ->middleware('throttle:20,1');
        Route::post('/organizations/{organization}/social-listening/runs', [AdminSocialListeningController::class, 'queueRun'])
            ->middleware('throttle:10,1');

        // Phase 5 — CRM
        Route::get('/crm/overview', [AdminCrmController::class, 'overview']);
        Route::get('/crm/entries/export', [AdminCrmController::class, 'export'])
            ->middleware('throttle:10,1');
        Route::get('/crm/entries', [AdminCrmController::class, 'entries']);
        Route::post('/crm/entries/archive', [AdminCrmController::class, 'archive'])
            ->middleware('throttle:30,1');
        Route::post('/crm/entries/restore', [AdminCrmController::class, 'restore'])
            ->middleware('throttle:30,1');
        Route::get('/crm/entries/{entry}', [AdminCrmController::class, 'show']);
        Route::patch('/crm/entries/{entry}', [AdminCrmController::class, 'update'])
            ->middleware('throttle:60,1');
        Route::post('/crm/entries/{entry}/notes', [AdminCrmController::class, 'storeNote'])
            ->middleware('throttle:60,1');
        Route::post('/crm/entries/{entry}/duplicate-dismiss', [AdminCrmController::class, 'dismissDuplicate'])
            ->middleware('throttle:30,1');
        Route::post('/crm/entries/{entry}/complete-follow-up', [AdminCrmController::class, 'completeFollowUp'])
            ->middleware('throttle:30,1');
        Route::get('/crm/activity', [AdminCrmController::class, 'activity']);
        Route::get('/organizations/{organization}/crm/review-policy', [AdminCrmController::class, 'showReviewPolicy']);
        Route::put('/organizations/{organization}/crm/review-policy', [AdminCrmController::class, 'updateReviewPolicy'])
            ->middleware('throttle:20,1');
    });
});
