<?php

namespace App\Livewire;

use App\Services\OpenApplications;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class MartianRepublicStats extends Component
{
    public function render()
    {
        $martiansCount = DB::table('feed')
            ->where('tag', 'GP')
            ->count();

        // Open applications: mined on the chain, not a citizen yet.
        $applicantsCount = OpenApplications::constrain(DB::table('users'), 'users.id')
            ->whereNotIn('users.id', OpenApplications::HIDDEN)
            ->count();

        $newarrivalsCount = DB::table('profile')
            ->count();

        $citizensCount = DB::table('feed')
            ->where('tag', 'CT')
            ->count();

        $openProposalsCount = DB::table('proposals')
            ->whereRaw('DATE_ADD(mined, INTERVAL duration DAY) > ?', [Carbon::now()])
            ->count();

        return view('livewire.martian-republic-stats', compact('martiansCount', 'citizensCount', 'openProposalsCount', 'applicantsCount', 'newarrivalsCount'));
    }
}
