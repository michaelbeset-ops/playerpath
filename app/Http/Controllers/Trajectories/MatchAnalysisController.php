<?php

namespace App\Http\Controllers\Trajectories;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\MatchAnalysis;
use App\Models\Player;
use App\Models\Trajectory;
use App\Models\User;
use App\Notifications\WedstrijdanalyseAangevraagd;
use App\Notifications\WedstrijdanalyseKlaar;
use App\Support\Trainers\TrainerScope;
use App\Support\Trajectories\ClientFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

/** De klant vraagt een wedstrijdanalyse aan, de school schrijft hem. */
class MatchAnalysisController extends Controller
{
    public function store(Request $request, Player $player, TrainerScope $scope): RedirectResponse
    {
        $this->authorize('create', [MatchAnalysis::class, $player]);

        $user = $request->user();
        $school = $user->can('createReport', $player);
        $data = $request->validate([
            'opponent' => ['required', 'string', 'max:80'],
            'played_on' => ['required', 'date', 'before_or_equal:today', 'after:'.now()->subYears(2)->toDateString()],
            'question' => ['nullable', 'string', 'max:1000'],
            'video_url' => ['nullable', 'url:http,https', 'max:500'],
            'analysis' => [$school ? 'required' : 'prohibited', 'string', 'max:10000'],
        ], $this->meldingen(), $this->namen());

        $analyse = MatchAnalysis::create([
            ...$data,
            'player_id' => $player->id,
            'trajectory_id' => Trajectory::query()->active()->where('player_id', $player->id)->latest('starts_on')->value('id'),
            ...($school ? ['analysed_by' => $user->id, 'completed_at' => now()] : ['requested_by' => $user->id]),
        ]);

        if ($school) {
            Notification::send(ClientFile::audience($player), new WedstrijdanalyseKlaar($analyse));

            return back()->with('status', "De analyse staat klaar voor {$player->first_name}.");
        }

        // Alleen wie hem ook kan maken: de eigenaar, en de trainer van dit kind.
        $team = User::ofCurrentSchool()->role([Role::Eigenaar->value, Role::Trainer->value])->whereNull('deactivated_at')->get()
            ->filter(fn (User $u) => $u->isEigenaar() || ($scope->isCoupled($u) && $scope->ownsPlayer($u, $player)));
        Notification::send($team, new WedstrijdanalyseAangevraagd($analyse));

        return back()->with('status', 'Je aanvraag is verstuurd. Je krijgt bericht als de analyse klaar is.');
    }

    public function update(Request $request, MatchAnalysis $analysis): RedirectResponse
    {
        $this->authorize('update', $analysis);

        $data = $request->validate(['analysis' => ['required', 'string', 'max:10000']], $this->meldingen(), $this->namen());
        $nieuw = $analysis->completed_at === null;

        $analysis->update([...$data, 'analysed_by' => $request->user()->id, 'completed_at' => $analysis->completed_at ?? now()]);

        // Een tikfout verbeteren is geen nieuws.
        if ($nieuw) {
            Notification::send(ClientFile::audience($analysis->player), new WedstrijdanalyseKlaar($analysis));
        }

        return back()->with('status', $nieuw ? 'De analyse is klaar. De klant heeft bericht gekregen.' : 'De analyse is aangepast.');
    }

    public function destroy(MatchAnalysis $analysis): RedirectResponse
    {
        $this->authorize('delete', $analysis);
        $analysis->delete();

        return back()->with('status', 'De wedstrijdanalyse is verwijderd.');
    }

    /** @return array<string, string> */
    protected function meldingen(): array
    {
        return [
            'video_url.url' => 'Plak de hele link, met https:// ervoor.',
            'played_on.before_or_equal' => 'Kies een wedstrijd die al gespeeld is.',
            'analysis.required' => 'Schrijf eerst je analyse.',
        ];
    }

    /** @return array<string, string> */
    protected function namen(): array
    {
        return ['opponent' => 'De tegenstander', 'played_on' => 'De datum', 'question' => 'De vraag', 'video_url' => 'De link', 'analysis' => 'De analyse'];
    }
}
