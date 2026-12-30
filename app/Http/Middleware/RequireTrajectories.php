<?php

namespace App\Http\Middleware;

use App\Support\Enrollment\EnrollmentSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Trajecten zet een school zelf aan. Uit is echt dicht, net als bij een functie. */
class RequireTrajectories
{
    public function handle(Request $request, Closure $next): Response
    {
        $school = $request->user()?->school;

        abort_unless($school !== null && EnrollmentSettings::for($school)->privateLessons('trajectories'), 404);

        return $next($request);
    }
}
