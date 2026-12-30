<?php

namespace App\Http\Controllers\Trajectories;

use App\Http\Controllers\Controller;
use App\Models\MediaItem;
use App\Models\Player;
use App\Models\Trajectory;
use App\Notifications\BeeldenGedeeld;
use App\Support\Media\ClientMedia;
use App\Support\Trajectories\ClientFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Foto's en video's bij een klant. Bekijken gaat altijd hierlangs, met de
 * controle erbij; er bestaat geen adres dat zonder inlog werkt.
 */
class MediaController extends Controller
{
    public function __construct(protected ClientMedia $media) {}

    /** Een foto in één keer, of het begin van een video. */
    public function store(Request $request, Player $player): JsonResponse
    {
        $this->authorize('create', [MediaItem::class, $player]);

        $data = $request->validate([
            'kind' => ['required', 'in:photo,video'],
            'caption' => ['nullable', 'string', 'max:200'],
            'file' => ['required_if:kind,photo', 'file', 'max:5120'],
            'size' => ['required_if:kind,video', 'integer', 'min:1', 'max:'.ClientMedia::MAX_VIDEO],
        ], [
            'size.max' => 'Een video mag hooguit 200 MB zijn. Knip hem korter of deel hem in tweeën.',
            'file.max' => 'Deze foto is te groot.',
        ], ['file' => 'De foto', 'size' => 'De grootte', 'caption' => 'Het bijschrift']);

        $traject = Trajectory::query()->active()->where('player_id', $player->id)->latest('starts_on')->first();

        if ($data['kind'] === MediaItem::PHOTO) {
            $item = $this->media->photo($player, $traject, $request->user(), $request->file('file'), $data['caption'] ?? null);
            $this->meld($player);
        } else {
            $item = $this->media->startVideo($player, $traject, $request->user(), (int) $data['size'], $data['caption'] ?? null);
        }

        return response()->json(['id' => $item->id, 'chunk' => ClientMedia::STUK], 201);
    }

    public function chunk(Request $request, MediaItem $media): JsonResponse
    {
        $this->authorize('upload', $media);

        $request->validate(['offset' => ['required', 'integer', 'min:0'], 'chunk' => ['required', 'file', 'max:2048']]);

        return response()->json(['received' => $this->media->append($media, $request->integer('offset'), $request->file('chunk'))]);
    }

    public function finish(MediaItem $media): JsonResponse
    {
        $this->authorize('upload', $media);

        $this->media->finishVideo($media);
        $this->meld($media->player);

        return response()->json(['id' => $media->id]);
    }

    public function show(Request $request, MediaItem $media): BinaryFileResponse
    {
        $this->authorize('view', $media);
        abort_unless($media->isReady() && Storage::disk(MediaItem::DISK)->exists($media->path), 404);

        $naam = str($media->player->first_name)->slug().'-'.$media->created_at->format('Y-m-d').'-'.$media->id.'.'.pathinfo($media->path, PATHINFO_EXTENSION);

        // Als bestand en niet als stroom: zo kan een telefoon in een video
        // vooruitspoelen zonder hem helemaal op te halen.
        return response()->file(Storage::disk(MediaItem::DISK)->path($media->path), [
            'Content-Type' => $media->mime,
            'Content-Disposition' => ($request->routeIs('media.download') ? 'attachment' : 'inline')."; filename=\"{$naam}\"",
            // Een bestandsantwoord is uit zichzelf openbaar; dit nooit.
        ])->setPrivate();
    }

    public function destroy(Request $request, MediaItem $media): RedirectResponse|JsonResponse
    {
        $this->authorize('delete', $media);
        $media->delete();

        return $request->expectsJson() && ! $request->hasHeader('X-Inertia')
            ? response()->json([])
            : back()->with('status', 'Verwijderd. Niemand kan het beeld nog zien.');
    }

    /** Tien foto's achter elkaar is één bericht, geen tien. */
    protected function meld(Player $player): void
    {
        if (Cache::add('beelden-gemeld:'.$player->id, true, now()->addMinutes(30))) {
            Notification::send(ClientFile::audience($player), new BeeldenGedeeld($player));
        }
    }
}
