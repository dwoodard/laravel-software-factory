<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Services\LoginLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class OpenLinkController extends Controller
{
    public function __invoke(Request $request, string $code, LoginLinks $links): RedirectResponse
    {
        [$user, $factory, $item] = $links->consume($code) ?? abort(404);

        // Membership can change between issuing and opening the link.
        abort_unless(Gate::forUser($user)->allows('view', $factory), 404);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('factory.show', array_filter(['factory' => $factory->uuid, 'item' => $item]));
    }
}
