<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ApplyInterfaceLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class InterfaceLanguageController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate(['locale' => ['required', 'string', Rule::in(ApplyInterfaceLocale::SUPPORTED)]]);
        abort_unless(ApplyInterfaceLocale::clientWorkspace($request->user()), 403);

        $request->user()->forceFill(['locale' => $data['locale'] === 'en' ? null : $data['locale']])->save();

        return back();
    }
}
