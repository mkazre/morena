<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\User;
use App\Services\FileStore;
use App\Services\ProfilePhoto;
use Illuminate\Http\Request;

/** Profile pictures: everyone sets their own (me/photo); admin and HR set anyone's (staff/{id}/photo). */
class ProfilePhotoController extends Controller
{
    /** GET /users/{user}/photo — signed-in users only; never public (the business card has its own public photo link). */
    public function show(User $user)
    {
        abort_unless($user->photo_path, 404);

        return FileStore::serve($user->photo_path, null, null, true, ['Cache-Control' => 'private, max-age=604800']);
    }

    public function storeMine(Request $request)
    {
        $request->validate(['photo' => ProfilePhoto::RULES]);
        ProfilePhoto::store($request->user(), $request->file('photo'));

        return ['photo_url' => $request->user()->photoUrl()];
    }

    public function destroyMine(Request $request)
    {
        ProfilePhoto::remove($request->user());

        return ['photo_url' => null];
    }

    public function storeFor(Request $request, Staff $staff)
    {
        $request->validate(['photo' => ProfilePhoto::RULES]);
        ProfilePhoto::store($staff->user, $request->file('photo'));

        return ['photo_url' => $staff->user->photoUrl()];
    }

    public function destroyFor(Staff $staff)
    {
        ProfilePhoto::remove($staff->user);

        return ['photo_url' => null];
    }
}
