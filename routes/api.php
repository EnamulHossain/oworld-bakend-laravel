<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\UserProfileController;
use App\Http\Controllers\Api\WishlistController;
use App\Http\Controllers\Api\StorePostInteractionController;
use App\Http\Controllers\Api\StoreFollowController;
use App\Http\Controllers\Api\AdminStoreOnboardingController;
use App\Http\Controllers\Api\SignupOtpController;
use App\Http\Controllers\Api\PasswordOtpController;
use App\Http\Controllers\Api\PhoneVerificationController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('signup-otp/send', [SignupOtpController::class, 'send'])->middleware('throttle:5,1,signup-otp-send:');
    Route::post('signup-otp/verify', [SignupOtpController::class, 'verify'])->middleware('throttle:10,1,signup-otp-verify:');
    Route::post('check-availability', [AuthController::class, 'checkAvailability'])->middleware('throttle:60,1,signup-availability:');
    Route::post('login', [AuthController::class, 'login']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('password-otp/send', [PasswordOtpController::class, 'send'])->middleware('throttle:5,1');
    Route::post('password-otp/verify', [PasswordOtpController::class, 'verify'])->middleware('throttle:10,1');
    Route::post('password-otp/reset', [PasswordOtpController::class, 'reset'])->middleware('throttle:10,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword']);
    Route::get('me', [AuthController::class, 'me'])->middleware('auth:sanctum');
    Route::get('google/redirect', [AuthController::class, 'redirectToGoogle']);
    Route::get('google/callback', [AuthController::class, 'handleGoogleCallback']);
});

Route::get('public/categories', [PublicController::class, 'categories']);
Route::get('public/categories/{id}', [PublicController::class, 'categoryDetail']);
Route::get('public/facilities', [PublicController::class, 'facilities']);
Route::get('public/areas', [PublicController::class, 'areas']);
Route::get('public/events', [PublicController::class, 'events']);
Route::get('public/events/highlights', [PublicController::class, 'eventHighlights']);
Route::get('public/events/{event}', [PublicController::class, 'eventDetail']);
Route::get('public/offers', [PublicController::class, 'offers']);
Route::get('public/offers/highlights', [PublicController::class, 'offerHighlights']);
Route::get('public/offers/{offer}', [PublicController::class, 'offerDetail']);
Route::get('public/organizations', [PublicController::class, 'organizations']);
Route::get('public/organizations/{organization}', [PublicController::class, 'organizationDetail']);
Route::get('public/highlights', [PublicController::class, 'highlights']);
Route::get('public/content-blocks', [PublicController::class, 'contentBlocks']);
Route::get('public/attributes', [PublicController::class, 'attributes']);
Route::get('public/search', [PublicController::class, 'search']);
Route::get('public/settings/{key}', [PublicController::class, 'setting']);
Route::post('public/coupons/validate', [PublicController::class, 'validateCoupon']);
Route::post('public/analytics/events', [PublicController::class, 'trackAnalyticsEvent'])->middleware('throttle:240,1');
Route::post('highlights/{highlight}/share', [PublicController::class, 'shareHighlight']);
Route::get('public/store-posts/{post}/comments', [StorePostInteractionController::class, 'comments']);

Route::middleware(['auth:sanctum', \App\Http\Middleware\EnforceStaffPermissions::class])->group(function () {
    Route::post('branch-access/branches', [\App\Http\Controllers\Api\BranchManagerController::class, 'createBranch']);
    Route::get('branch-access', [\App\Http\Controllers\Api\BranchManagerController::class, 'index']);
    Route::post('branch-access', [\App\Http\Controllers\Api\BranchManagerController::class, 'invite']);
    Route::post('branch-access/{assignment}/accept', [\App\Http\Controllers\Api\BranchManagerController::class, 'accept']);
    Route::post('branch-access/{assignment}/session', [\App\Http\Controllers\Api\BranchManagerController::class, 'session']);
    Route::delete('branch-access/{assignment}', [\App\Http\Controllers\Api\BranchManagerController::class, 'revoke']);
    Route::post('phone-verification/verify', [PhoneVerificationController::class, 'verify'])->middleware('throttle:10,1');
    Route::put('store-profiles/{user}/locations', [\App\Http\Controllers\Api\BranchLocationController::class, 'update']);
    Route::get('store-profiles/{user}', [OrganizationController::class, 'showStoreProfile']);
    Route::put('store-profiles/{user}', [OrganizationController::class, 'updateProfile']);
    Route::get('profile', [UserProfileController::class, 'show']);
    Route::get('profile/coupons', [UserProfileController::class, 'coupons']);
    Route::match(['put', 'patch'], 'profile', [UserProfileController::class, 'update']);
    Route::post('profile/avatar', [UserProfileController::class, 'updateAvatar']);
    Route::post('profile/password', [UserProfileController::class, 'updatePassword']);
    Route::post('organization/verification', [OrganizationController::class, 'submitVerification']);

    Route::get('wishlist', [WishlistController::class, 'index']);
    Route::post('wishlist', [WishlistController::class, 'store']);
    Route::delete('wishlist', [WishlistController::class, 'destroy']);

    Route::post('coupons/claim', [PublicController::class, 'claimCoupon']);
    Route::post('coupons/redeem', [PublicController::class, 'redeemCoupon']);
    Route::get('highlights/reactions', [PublicController::class, 'highlightReactions']);
    Route::post('highlights/{highlight}/react', [PublicController::class, 'reactToHighlight']);
    Route::get('store-posts/{post}/status', [StorePostInteractionController::class, 'status']);
    Route::post('store-posts/{post}/like', [StorePostInteractionController::class, 'toggleLike']);
    Route::post('store-posts/{post}/comments', [StorePostInteractionController::class, 'addComment']);
    Route::get('stores/{organization}/follow', [StoreFollowController::class, 'status']);
    Route::post('stores/{organization}/follow', [StoreFollowController::class, 'toggle']);
});

Route::middleware(['auth:sanctum', 'role:admin|superAdmin', \App\Http\Middleware\EnforceStaffPermissions::class])->prefix('admin')->group(function () {
    Route::get('bulk-upload', [\App\Http\Controllers\Api\AdminBulkUploadController::class, 'index']);
    Route::get('bulk-upload/template', [\App\Http\Controllers\Api\AdminBulkUploadController::class, 'template']);
    Route::post('bulk-upload', [\App\Http\Controllers\Api\AdminBulkUploadController::class, 'store'])->middleware('throttle:10,1');
    Route::get('store-onboardings', [AdminStoreOnboardingController::class, 'index']);
    Route::get('store-onboardings/{organization}', [AdminStoreOnboardingController::class, 'show']);
    Route::get('store-onboarding-documents/{document}', [AdminStoreOnboardingController::class, 'document']);
    Route::patch('store-onboardings/{organization}/approve', [AdminStoreOnboardingController::class, 'approve']);
    Route::patch('store-onboardings/{organization}/reject', [AdminStoreOnboardingController::class, 'reject']);
    Route::get('staff-access', function (\Illuminate\Http\Request $request) {
        $custom = $request->user()->roles->filter(fn ($role) => !in_array($role->name, \App\Http\Controllers\Api\RoleManagementController::BUILTIN, true));
        return response()->json(['restricted' => $request->user()->role === 'admin' && $custom->isNotEmpty(),
            'permissions' => $custom->flatMap(fn ($role) => $role->permissions->pluck('name'))->unique()->values()]);
    });
    Route::middleware('role:superAdmin')->group(function () {
        Route::get('roles', [\App\Http\Controllers\Api\RoleManagementController::class, 'index']);
        Route::post('roles', [\App\Http\Controllers\Api\RoleManagementController::class, 'store']);
        Route::put('roles/{role}', [\App\Http\Controllers\Api\RoleManagementController::class, 'update']);
        Route::delete('roles/{role}', [\App\Http\Controllers\Api\RoleManagementController::class, 'destroy']);
        Route::put('role-assignments/{user}', [\App\Http\Controllers\Api\RoleManagementController::class, 'assign']);
    });
    Route::get('users', [AdminController::class, 'users']);
    Route::patch('users/{user}/role', [AdminController::class, 'updateUserRole']);
    Route::get('admins', [AdminController::class, 'admins']);
    Route::post('admins/assign-bulk', [AdminController::class, 'assignAdminsBulk']);
    Route::post('admins/{user}/assign', [AdminController::class, 'assignAdmin']);
    Route::patch('admins/{user}/status', [AdminController::class, 'updateAdminStatus']);
    Route::delete('users/{user}', [AdminController::class, 'deleteUser']);
    Route::get('organizations', [AdminController::class, 'organizations']);
    Route::post('organizations', [AdminController::class, 'storeOrganization']);
    Route::post('organizations/upload-image', [AdminController::class, 'uploadOrganizationImage']);
    Route::get('organizations/{user}', [AdminController::class, 'showOrganization']);
    Route::put('organizations/{user}', [AdminController::class, 'updateOrganization']);
    Route::put('organizations/{user}/status', [AdminController::class, 'updateOrganizationStatus']);
    Route::get('organizations/{user}/posts', [AdminController::class, 'listOrganizationPosts']);
    Route::post('organizations/{user}/posts', [AdminController::class, 'storeOrganizationPost']);
    Route::put('organizations/{user}/posts/{post}', [AdminController::class, 'updateOrganizationPost']);
    Route::delete('organizations/{user}/posts/{post}', [AdminController::class, 'deleteOrganizationPost']);
    Route::post('organizations/posts/upload-media', [AdminController::class, 'uploadOrganizationPostMedia']);
    Route::get('stats', [AdminController::class, 'stats']);
    Route::get('analytics/clicks', [AdminController::class, 'analyticsClicks']);

    Route::get('categories', [AdminController::class, 'listCategories']);
    Route::post('categories', [AdminController::class, 'storeCategory']);
    Route::put('categories/reorder', [AdminController::class, 'reorderCategories']);
    Route::put('categories/{category}', [AdminController::class, 'updateCategory']);
    Route::delete('categories/{category}', [AdminController::class, 'deleteCategory']);
    Route::post('categories/upload-image', [AdminController::class, 'uploadCategoryImage']);

    Route::get('facilities', [AdminController::class, 'listFacilities']);
    Route::post('facilities', [AdminController::class, 'storeFacility']);
    Route::put('facilities/reorder', [AdminController::class, 'reorderFacilities']);
    Route::put('facilities/{facility}', [AdminController::class, 'updateFacility']);
    Route::delete('facilities/{facility}', [AdminController::class, 'deleteFacility']);
    Route::post('facilities/upload-image', [AdminController::class, 'uploadFacilityImage']);

    Route::get('areas', [AdminController::class, 'listAreas']);
    Route::post('areas', [AdminController::class, 'storeArea']);
    Route::put('areas/{area}', [AdminController::class, 'updateArea']);
    Route::delete('areas/{area}', [AdminController::class, 'deleteArea']);

    Route::get('events', [AdminController::class, 'listEvents']);
    Route::post('events', [OrganizationController::class, 'storeEvent']);
    Route::put('events/reorder', [AdminController::class, 'reorderEvents']);
    Route::put('events/{event}', [OrganizationController::class, 'updateEvent']);
    Route::delete('events/{event}', [AdminController::class, 'deleteEvent']);
    Route::post('events/upload-banner', [AdminController::class, 'uploadEventBanner']);
    Route::post('events/upload-thumbnail', [AdminController::class, 'uploadEventThumbnail']);

    Route::get('offers', [AdminController::class, 'listOffers']);
    Route::post('offers', [OrganizationController::class, 'storeOffer']);
    Route::put('offers/reorder', [AdminController::class, 'reorderOffers']);
    Route::put('offers/{offer}', [OrganizationController::class, 'updateOffer']);
    Route::delete('offers/{offer}', [AdminController::class, 'deleteOffer']);
    Route::post('offers/upload-media', [AdminController::class, 'uploadOfferMedia']);
    Route::get('coupons', [AdminController::class, 'listCoupons']);
    Route::post('coupons', [AdminController::class, 'storeCoupon']);
    Route::put('coupons/{coupon}', [AdminController::class, 'updateCoupon']);
    Route::delete('coupons/{coupon}', [AdminController::class, 'deleteCoupon']);
    Route::post('coupons/upload-image', [AdminController::class, 'uploadCouponImage']);

    Route::get('highlights', [AdminController::class, 'listHighlights']);
    Route::post('highlights', [AdminController::class, 'storeHighlight']);
    Route::put('highlights/{highlight}', [AdminController::class, 'updateHighlight']);
    Route::delete('highlights/{highlight}', [AdminController::class, 'deleteHighlight']);
    Route::post('highlights/upload', [AdminController::class, 'uploadHighlightMedia']);

    Route::get('settings', [AdminController::class, 'listSettings']);
    Route::post('settings', [AdminController::class, 'storeSetting']);
    Route::put('settings/{setting}', [AdminController::class, 'updateSetting']);
    Route::delete('settings/{setting}', [AdminController::class, 'deleteSetting']);
    Route::post('settings/upload', [AdminController::class, 'uploadSettingImage']);

    Route::get('content-blocks', [AdminController::class, 'listContentBlocks']);
    Route::get('content-blocks/{contentBlock}', [AdminController::class, 'showContentBlock']);
    Route::post('content-blocks', [AdminController::class, 'storeContentBlock']);
    Route::post('content-blocks/upload-thumbnail', [AdminController::class, 'uploadContentBlockThumbnail']);
    Route::put('content-blocks/{contentBlock}', [AdminController::class, 'updateContentBlock']);
    Route::put('content-blocks/{contentBlock}/items', [AdminController::class, 'updateContentBlockItems']);
    Route::delete('content-blocks/{contentBlock}', [AdminController::class, 'deleteContentBlock']);

    Route::get('attributes', [AdminController::class, 'listAttributes']);
    Route::post('attributes', [AdminController::class, 'storeAttribute']);
    Route::put('attributes/{attribute}', [AdminController::class, 'updateAttribute']);
    Route::delete('attributes/{attribute}', [AdminController::class, 'deleteAttribute']);
});

Route::middleware(['auth:sanctum', 'role:organization'])->prefix('organization')->group(function () {
    Route::get('stats', [OrganizationController::class, 'stats']);
    Route::get('profile', [OrganizationController::class, 'profile']);
    Route::put('profile', [OrganizationController::class, 'updateProfile']);
    Route::post('profile/upload-image', [OrganizationController::class, 'uploadProfileImage']);
    Route::put('branches', [OrganizationController::class, 'syncBranches']);
    Route::delete('branches/{branch}', [OrganizationController::class, 'removeBranch']);
    Route::get('categories', [OrganizationController::class, 'categories']);
    Route::get('attributes', [OrganizationController::class, 'attributes']);
    Route::get('posts', [OrganizationController::class, 'listPosts']);
    Route::post('posts', [OrganizationController::class, 'storePost']);
    Route::put('posts/{post}', [OrganizationController::class, 'updatePost']);
    Route::delete('posts/{post}', [OrganizationController::class, 'deletePost']);
    Route::post('posts/upload-media', [OrganizationController::class, 'uploadPostMedia']);

    Route::get('events', [OrganizationController::class, 'listEvents']);
    Route::post('events', [OrganizationController::class, 'storeEvent']);
    Route::put('events/{event}', [OrganizationController::class, 'updateEvent']);
    Route::delete('events/{event}', [OrganizationController::class, 'deleteEvent']);
    Route::post('events/upload-banner', [OrganizationController::class, 'uploadBanner']);
    Route::post('events/upload-thumbnail', [OrganizationController::class, 'uploadThumbnail']);

    Route::get('offers', [OrganizationController::class, 'listOffers']);
    Route::get('offers/branch-requests', [OrganizationController::class, 'branchOfferRequests']);
    Route::post('offers', [OrganizationController::class, 'storeOffer']);
    Route::post('offers/with-post', [OrganizationController::class, 'storeOfferWithPost']);
    Route::put('offers/{offer}', [OrganizationController::class, 'updateOffer']);
    Route::post('offers/{offer}/branch-request/{decision}', [OrganizationController::class, 'decideBranchOfferRequest']);
    Route::delete('offers/{offer}', [OrganizationController::class, 'deleteOffer']);
    Route::post('offers/upload-media', [OrganizationController::class, 'uploadOfferMedia']);
});
