<?php

namespace App\Livewire;

use Illuminate\Support\Facades\DB;
use Livewire\Component;

class CivicStatusFeed extends Component
{
    public $activities;

    public function mount()
    {
        $activities = DB::table('feed')
            ->leftJoin('citizen', 'feed.userid', '=', 'citizen.userid')
            ->whereIn('tag', ['GP', 'ED', 'CT', 'PR'])
            ->orderByDesc('mined')
            ->take(8)
            ->get([
                'feed.*',
                DB::raw("CONCAT(citizen.firstname, ' ', citizen.lastname) as citizenName"),
            ]);

        $this->activities = $activities->map(function ($activity) {
            $citizenName = e($activity->citizenName ?: 'An anonymous user');
            $link = self::safeLink($activity->embedded_link) ?? '#';

            switch ($activity->tag) {
                case 'ED':
                    $endorsed = DB::table('citizen')
                        ->where('public_address', $activity->message)
                        ->select(DB::raw("CONCAT(firstname, ' ', lastname) as fullname"))
                        ->first();
                    $endorsedName = e($endorsed ? $endorsed->fullname : 'someone');
                    $actionWord = "<a rel='noopener noreferrer' href='{$link}'>endorsed</a>";
                    $activity->displayMessage = "{$citizenName} {$actionWord} {$endorsedName}";
                    break;
                case 'CT':
                    $actionWord = "<a rel='noopener noreferrer' href='{$link}'>became a citizen</a>";
                    $activity->displayMessage = "{$citizenName} {$actionWord}";
                    break;
                case 'GP':
                    $actionWord = "<a rel='noopener noreferrer' href='{$link}'>joined the Republic</a>";
                    $activity->displayMessage = "{$citizenName} {$actionWord}";
                    break;
                case 'PR':
                    $actionWord = "<a rel='noopener noreferrer' href='{$link}'>submitted a proposal</a>";
                    $activity->displayMessage = "{$citizenName} {$actionWord}";
                    break;
            }

            return $activity;
        });
    }

    public function render()
    {
        return view('livewire.civic-status-feed');
    }

    /** Only links to Marscoin's IPFS gateway, escaped for an attribute; otherwise none. */
    private static function safeLink(?string $link): ?string
    {
        if (! is_string($link) || ! preg_match('~^https://ipfs\.marscoin\.org/ipfs/[A-Za-z0-9]+(/[A-Za-z0-9._-]*)*$~', $link)) {
            return null;
        }

        return e($link);
    }
}
