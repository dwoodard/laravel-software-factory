<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Services\Notifier;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'notifications' => ((array) $request->user()->notification_settings) + ['channel' => 'none', 'ntfy_topic' => '', 'quiet_start' => '22:00', 'quiet_end' => '07:00', 'timezone' => config('app.timezone')],
        ]);
    }

    /**
     * Where and when the factory may reach this person: a spec to approve, a change to review, a question, a run stopped
     * by a limit. An ntfy topic is readable by anyone who knows its name, so it must be long and hard to guess.
     */
    public function notifications(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'in:none,'.implode(',', array_keys(Notifier::CHANNELS))],
            'ntfy_topic' => ['nullable', 'required_if:channel,ntfy', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'quiet_start' => ['required', 'date_format:H:i'],
            'quiet_end' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'timezone:all'],
        ], ['ntfy_topic.min' => 'Use a topic of at least 16 random letters and numbers: anyone who knows it can read your notifications.']);

        $request->user()->update(['notification_settings' => $data]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Notifications saved.')]);

        return to_route('profile.edit');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
