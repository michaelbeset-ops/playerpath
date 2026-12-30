<?php

namespace App\Support\Media;

use App\Models\MediaItem;
use App\Models\Player;
use App\Models\Trajectory;
use App\Models\User;
use App\Support\Enrollment\EnrollmentSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Foto's en video's voor een klant: de enige plek waar ze binnenkomen.
 *
 * Een foto wordt verkleind en opnieuw opgeslagen, zodat de plek waar hij is
 * gemaakt er niet in blijft zitten. Een video komt in stukken binnen: zo hangt
 * het niet af van hoe groot een upload op de server mag zijn, en gaat hij
 * verder waar hij was als de verbinding op het veld even wegvalt.
 */
class ClientMedia
{
    /** De langste zijde van een opgeslagen foto. */
    public const ZIJDE = 1600;

    public const MAX_VIDEO = 200 * 1024 * 1024;

    /** Alles van één school bij elkaar. */
    public const MAX_SCHOOL = 5 * 1024 * 1024 * 1024;

    /** Zo groot stuurt de browser de stukken; ruim onder elke gebruikelijke limiet. */
    public const STUK = 900 * 1024;

    /** Wat het bestand écht is => extensie. */
    protected const VIDEOS = ['video/mp4' => 'mp4', 'video/x-m4v' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm'];

    public function photo(Player $player, ?Trajectory $traject, User $door, UploadedFile $bestand, ?string $bijschrift): MediaItem
    {
        $inhoud = $this->verklein($bestand);
        $this->ruimte($player, strlen($inhoud));

        $pad = $this->pad($player, 'jpg');
        Storage::disk(MediaItem::DISK)->put($pad, $inhoud);

        return $this->maak($player, $traject, $door, [
            'kind' => MediaItem::PHOTO, 'path' => $pad, 'mime' => 'image/jpeg', 'size' => strlen($inhoud),
            'caption' => $bijschrift, 'ready_at' => now(),
        ]);
    }

    public function startVideo(Player $player, ?Trajectory $traject, User $door, int $grootte, ?string $bijschrift): MediaItem
    {
        $this->ruimte($player, $grootte);

        $pad = $this->pad($player, 'part');
        Storage::disk(MediaItem::DISK)->put($pad, '');

        return $this->maak($player, $traject, $door, ['kind' => MediaItem::VIDEO, 'path' => $pad, 'size' => $grootte, 'caption' => $bijschrift]);
    }

    /**
     * Een stuk erachter plakken, als het aansluit op wat er al staat.
     *
     * @return int hoeveel er nu binnen is; de browser gaat daar verder
     */
    public function append(MediaItem $item, int $vanaf, UploadedFile $stuk): int
    {
        $bestand = fopen(Storage::disk(MediaItem::DISK)->path($item->path), 'c+b');
        abort_if($bestand === false, 409);

        try {
            // Twee keer hetzelfde stuk (de browser hoorde geen antwoord) mag
            // er nooit dubbel in komen.
            flock($bestand, LOCK_EX);
            $binnen = (int) fstat($bestand)['size'];

            if ($vanaf !== $binnen || $binnen + $stuk->getSize() > $item->size) {
                return $binnen;
            }

            fseek($bestand, 0, SEEK_END);
            fwrite($bestand, (string) file_get_contents($stuk->getRealPath()));
            fflush($bestand);

            return (int) fstat($bestand)['size'];
        } finally {
            flock($bestand, LOCK_UN);
            fclose($bestand);
        }
    }

    public function finishVideo(MediaItem $item): void
    {
        $schijf = Storage::disk(MediaItem::DISK);

        if (! $schijf->exists($item->path) || $schijf->size($item->path) !== $item->size) {
            throw ValidationException::withMessages(['file' => 'De video is niet helemaal binnengekomen. Probeer het nog eens.']);
        }

        // Kijken wat het is, niet geloven wat erop staat.
        $soort = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($schijf->path($item->path));

        if (! isset(self::VIDEOS[$soort])) {
            $item->delete();

            throw ValidationException::withMessages(['file' => 'Dit is geen video die we kunnen afspelen. Gebruik een mp4- of mov-bestand.']);
        }

        $pad = Str::beforeLast($item->path, '.').'.'.self::VIDEOS[$soort];
        $schijf->move($item->path, $pad);
        $item->update(['path' => $pad, 'mime' => $soort === 'video/x-m4v' ? 'video/mp4' : $soort, 'ready_at' => now()]);
    }

    /** @param array<string, mixed> $wat */
    protected function maak(Player $player, ?Trajectory $traject, User $door, array $wat): MediaItem
    {
        $maanden = (int) EnrollmentSettings::for($player->school)->get('private_lessons')['media_months'];

        return MediaItem::create([
            'player_id' => $player->id, 'trajectory_id' => $traject?->id, 'user_id' => $door->id,
            'expires_on' => now()->addMonthsNoOverflow($maanden)->toDateString(), ...$wat,
        ]);
    }

    /** Per school en per speler een map, met een naam die niet te raden is. */
    protected function pad(Player $player, string $extensie): string
    {
        return "media/{$player->school_id}/{$player->id}/".Str::random(40).'.'.$extensie;
    }

    protected function ruimte(Player $player, int $erbij): void
    {
        if ($erbij + (int) MediaItem::query()->sum('size') > self::MAX_SCHOOL) {
            throw ValidationException::withMessages(['file' => 'De ruimte voor beelden is vol. Haal eerst oude foto\'s of video\'s weg.']);
        }
    }

    protected function verklein(UploadedFile $bestand): string
    {
        $fout = fn (string $tekst) => ValidationException::withMessages(['file' => $tekst]);
        $maat = @getimagesize($bestand->getRealPath());

        if ($maat === false || ! function_exists('imagecreatetruecolor')) {
            throw $fout('Deze foto kunnen we niet lezen. Probeer een jpg of png.');
        }

        // Een klein bestand kan uitgepakt enorm zijn.
        if ($maat[0] * $maat[1] > 40_000_000) {
            throw $fout('Deze foto is te groot. Maak hem eerst kleiner.');
        }

        $bron = @imagecreatefromstring((string) file_get_contents($bestand->getRealPath()));

        if ($bron === false) {
            throw $fout('Deze foto kunnen we niet lezen. Probeer een jpg of png.');
        }

        $bron = ImageOrientation::upright($bron, $bestand->getRealPath());
        [$b, $h] = [imagesx($bron), imagesy($bron)];
        $schaal = min(1, self::ZIJDE / max($b, $h));
        [$nb, $nh] = [max(1, (int) round($b * $schaal)), max(1, (int) round($h * $schaal))];

        $doel = imagecreatetruecolor($nb, $nh);
        imagefill($doel, 0, 0, (int) imagecolorallocate($doel, 255, 255, 255));
        imagecopyresampled($doel, $bron, 0, 0, 0, 0, $nb, $nh, $b, $h);

        ob_start();
        imagejpeg($doel, null, 82);

        return (string) ob_get_clean();
    }
}
