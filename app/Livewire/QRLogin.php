<?php

namespace App\Livewire;

use App\Models\MSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class QRLogin extends Component
{
    // Shown to the page; the sign-in itself only trusts the sid kept in the
    // browser session (MSession::forThisBrowser), never one sent back.
    #[Locked]
    public $sid = null;

    public $qrCode = '';

    public $qrCodeImage = '';

    public function mount()
    {
        $this->generateQRCode();
    }

    public function generateQRCode()
    {
        if (! Auth::check()) {
            $session = MSession::forThisBrowser();

            $challenge = bin2hex(random_bytes(10)).'_'.time();
            $clist = array_filter(explode(',', (string) $session->v));
            array_push($clist, $challenge);
            if (count($clist) > 4) {
                $clist = array_slice($clist, -4);
            }

            $session->v = implode(',', $clist);
            $session->save();

            $this->sid = $session->sid;
            $url = "https://martianrepublic.org/api/marsauth?sid={$this->sid}&c={$challenge}&t=".dechex(time());

            try {
                $qrResult = QrCode::format('png')->size(250)->generate($url);
                $this->qrCodeImage = base64_encode(is_string($qrResult) ? $qrResult : (string) $qrResult);
            } catch (\Exception $e) {
                Log::error('QR Code generation failed', ['error' => $e->getMessage()]);
                $this->qrCodeImage = '';
            }
            $this->dispatch('sidUpdated', ['sid' => $this->sid]);
        }
    }

    public function render()
    {
        return view('livewire.q-r-login');
    }
}
