<?php

namespace App\Livewire;

use Carbon\Carbon;
use Livewire\Component;

class BlockchainActivityFeed extends Component
{
    public $activities = [];

    public $onloadDisplayCount = 8; // default value, can be dynamic

    public function loadRecentActivities()
    {
        $this->activities = \DB::table('feed')
            ->join('citizen', 'feed.userid', '=', 'citizen.userid')
            ->select('feed.*', 'citizen.displayname', 'citizen.firstname', 'citizen.lastname')
            ->orderByRaw('feed.mined IS NOT NULL, feed.mined DESC')
            ->take($this->onloadDisplayCount)
            ->get()
            ->map(function ($activity) {
                $activity->description = $this->formatActivityDescription($activity);
                $activity->mined = $activity->mined ? Carbon::parse($activity->mined) : null;

                return $activity;
            });
    }

    private function formatActivityDescription($activity)
    {
        $description = '';
        $embeddedLink = self::safeLink($activity->embedded_link);

        switch ($activity->tag) {
            case 'GP':
                $description = 'joined the general Martian ';
                if ($embeddedLink) {
                    $description .= " <a target='_blank' rel='noopener noreferrer' href='{$embeddedLink}'>public</a>.";
                }
                break;
            case 'CT':
                $description = 'was ';
                if ($embeddedLink) {
                    $description .= " <a target='_blank' rel='noopener noreferrer' href='{$embeddedLink}'>granted citizenship</a>.";
                }
                break;
            case 'ED':
                $description = 'endorsed a new ';
                if ($embeddedLink) {
                    $description .= " <a target='_blank' rel='noopener noreferrer' href='{$embeddedLink}'>citizenship application</a>.";
                }
                break;
            case 'PR':
                $description = 'launched a new voting proposal.';
                if ($embeddedLink) {
                    $description .= " <a target='_blank' rel='noopener noreferrer' href='{$embeddedLink}'>View Proposal</a>.";
                }
                break;
            case 'SP':
                $description = 'signed a post.';
                if ($embeddedLink) {
                    $description .= " <a target='_blank' rel='noopener noreferrer' href='{$embeddedLink}'>Read Post</a>.";
                }
                break;
            case 'LB':
                $description = 'made a logbook entry.';
                if ($embeddedLink) {
                    $description .= " <a target='_blank' rel='noopener noreferrer' href='{$embeddedLink}'>Read Entry</a>.";
                }
                break;
            default:
                $description = 'performed an unclassified activity.';
                break;
        }

        return $description;
    }

    public function mount()
    {
        $this->loadRecentActivities();
    }

    public function render()
    {
        return view('livewire.blockchain-activity-feed');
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
