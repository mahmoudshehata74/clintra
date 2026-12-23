<?php

namespace App\Filament\Pages;

use App\Support\Platform;
use App\Support\Refusal;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

final class Admins extends Page
{
    protected string $view = 'pages.admins';

    protected static ?string $title = 'المسؤولين';

    protected static ?string $slug = 'admins';

    #[Locked]
    public array $admins = [];

    #[Locked]
    public array $requests = [];

    #[Locked]
    public int $activeAdminCount = 0;

    #[Locked]
    public ?string $error = null;

    public static function canAccess(): bool
    {
        return AdminLog::canAccess();
    }

    public function mount(Platform $platform): void
    {
        $result = $platform->adminList(Auth::guard('platform')->id());
        if (! $result['ok']) {
            $this->error = Refusal::message($result);
            if ($result['reason'] === 'session_invalid') {
                session()->forget('platform_session_id');
                $this->redirect(route('filament.admin.auth.login'));
            }

            return;
        }
        $this->admins = $result['admins'];
        $this->requests = $result['requests'];
        $this->activeAdminCount = $result['active_admin_count'];
    }

    public function getHeading(): string
    {
        return '';
    }
}
