<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        return UserRole::Athlete === $request->user()->role
            ? redirect()->route('athlete.dashboard')
            : redirect()->route('races.index');
    }
}
