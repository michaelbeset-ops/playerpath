<?php

namespace App\Http\Controllers\Trajectories;

use App\Actions\Trajectories\StartTrajectory;
use App\Http\Controllers\Controller;
use App\Models\MatchAnalysis;
use App\Models\Player;
use App\Models\Training;
use App\Models\Trajectory;
use App\Support\Trajectories\ClientFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TrajectoryController extends Controller
{
    /** De school ziet alle lopende trajecten; een gezin gaat naar het eigen kind. */
    public function index(Request $request): Response|RedirectResponse
    {
        $this->authorize('viewAny', Trajectory::class);
        $user = $request->user();

        if (! $user->isEigenaar() && ! $user->isTrainer()) {
            $kinderen = Player::query()->whereKey($user->visiblePlayerIds())->orderBy('first_name')->get();
            abort_if($kinderen->isEmpty(), 404);

            if ($kinderen->count() === 1) {
                return redirect()->route('trajectories.show', $kinderen->first());
            }

            return Inertia::render('trajectories/Index', [
                'manage' => false,
                'players' => $kinderen->map(fn (Player $p) => ['id' => $p->id, 'name' => $p->first_name, 'photo' => $p->photo_url]),
                'trajectories' => [], 'finished' => [], 'requests' => [],
            ]);
        }

        $van = fn () => Trajectory::query()
            ->whereHas('player', fn ($q) => $q->visibleTo($user))
            ->with(['player', 'trainings:id,trajectory_id,starts_at,ends_at,cancelled_at']);

        $vorm = function (Trajectory $t) {
            $volgende = $t->trainings->whereNull('cancelled_at')->filter(fn (Training $tr) => $tr->starts_at->isFuture())->sortBy('starts_at')->first();

            return [
                'id' => $t->id,
                'name' => $t->name,
                'player' => ['id' => $t->player->id, 'name' => $t->player->full_name, 'photo' => $t->player->photo_url],
                ...$t->progress(),
                'next' => $volgende?->starts_at->translatedFormat('D j M').($volgende ? ' '.$volgende->starts_at->format('H:i') : ''),
            ];
        };

        return Inertia::render('trajectories/Index', [
            'manage' => true,
            'players' => Player::query()->active()->visibleTo($user)->orderBy('first_name')->orderBy('last_name')->get()
                ->map(fn (Player $p) => ['id' => $p->id, 'name' => $p->full_name, 'photo' => $p->photo_url]),
            'trajectories' => $van()->active()->orderBy('starts_on')->get()->map($vorm),
            'finished' => $van()->whereNotNull('completed_at')->latest('completed_at')->limit(20)->get()->map($vorm),
            'requests' => MatchAnalysis::query()->open()->whereHas('player', fn ($q) => $q->visibleTo($user))
                ->with('player')->oldest()->get()
                ->map(fn (MatchAnalysis $a) => [
                    'id' => $a->id, 'player_id' => $a->player_id, 'player' => $a->player->first_name,
                    'opponent' => $a->opponent, 'played_on' => $a->played_on->format('d-m-Y'),
                ]),
        ]);
    }

    public function show(Request $request, Player $player, ClientFile $dossier): Response
    {
        $this->authorize('view', $player);

        return Inertia::render('trajectories/Show', $dossier->for($request->user(), $player, $request->integer('traject') ?: null));
    }

    public function store(Request $request, Player $player, StartTrajectory $start): RedirectResponse
    {
        $this->authorize('create', [Trajectory::class, $player]);

        $traject = $start->handle($player, $this->gegevens($request));
        $aantal = $traject->trainings()->count();

        return redirect()->route('trajectories.show', $player)->with('status', $aantal === 0
            ? 'Het traject is begonnen.'
            : 'Het traject is begonnen. '.($aantal === 1 ? 'Eén training' : "{$aantal} trainingen").' uit de agenda staan erbij.');
    }

    public function update(Request $request, Trajectory $trajectory): RedirectResponse
    {
        $this->authorize('update', $trajectory);

        if ($request->has('completed')) {
            $klaar = $request->validate(['completed' => ['required', 'boolean']])['completed'];
            $trajectory->update(['completed_at' => $klaar ? now() : null]);

            return back()->with('status', $klaar ? 'Het traject is afgerond. Alles blijft te bekijken.' : 'Het traject loopt weer.');
        }

        $trajectory->update($this->gegevens($request));

        return back()->with('status', 'Het traject is aangepast.');
    }

    public function destroy(Trajectory $trajectory): RedirectResponse
    {
        $this->authorize('delete', $trajectory);

        $speler = $trajectory->player;
        $trajectory->delete();

        return redirect()->route('trajectories.show', $speler)->with('status', 'Het traject is weg. De trainingen, analyses en beelden staan er nog.');
    }

    /** @return array<string, mixed> */
    protected function gegevens(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'goal' => ['nullable', 'string', 'max:1000'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ], ['ends_on.after_or_equal' => 'Het einde ligt voor het begin.'], [
            'name' => 'De naam', 'goal' => 'Het doel', 'starts_on' => 'Het begin', 'ends_on' => 'Het einde',
        ]);
    }
}
