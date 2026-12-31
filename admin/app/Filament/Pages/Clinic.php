<?php

namespace App\Filament\Pages;

use App\Support\Platform;
use App\Support\Refusal;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

final class Clinic extends Page
{
    protected string $view = 'pages.clinic';

    protected static ?string $title = 'العيادة';

    protected static ?string $slug = 'clinic/{org}';

    #[Unexposed]
    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'clinic';
    }

    #[Locked]
    public ?array $clinic = null;

    #[Locked]
    public array $devices = [];

    #[Locked]
    public array $approvals = [];

    #[Locked]
    public int $activeAdminCount = 0;

    /** The clinic's stored attachments and its quota, in bytes (P7); null when the figure could not be read. */
    #[Locked]
    public ?array $attachmentUsage = null;

    /** The review assistant's mode, cap and this month's use (P10); null when it could not be read. */
    #[Locked]
    public ?array $reviewUsage = null;

    /** The automatic messages' switches, cap and this month's count (P9); null when they could not be read. */
    #[Locked]
    public ?array $messageUsage = null;

    #[Locked]
    public ?string $error = null;

    public static function canAccess(): bool
    {
        return AdminLog::canAccess();
    }

    public function mount(Platform $platform, string $org): void
    {
        abort_unless(preg_match('/^[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $org), 404);
        $result = $platform->orgDetail(Auth::guard('platform')->id(), $org);
        if (! $result['ok']) {
            $this->error = Refusal::message($result);
            if ($result['reason'] === 'session_invalid') {
                session()->forget('platform_session_id');
                $this->redirect(route('filament.admin.auth.login'));
            }

            return;
        }
        $this->clinic = $result['org'];
        $devices = $platform->orgDevices(Auth::guard('platform')->id(), $org);
        $approvals = $platform->orgApprovals(Auth::guard('platform')->id(), $org);
        if (! $devices['ok'] || ! $approvals['ok']) {
            $this->error = Refusal::message($devices['ok'] ? $approvals : $devices);
            return;
        }
        $this->devices = $devices['devices'];
        $locationNames = array_column($this->clinic['locations'], 'name', 'id');
        $this->approvals = array_map(fn ($approval) => $approval + [
            'location_name' => $locationNames[$approval['location_id']] ?? '',
        ], $approvals['approvals']);
        $this->activeAdminCount = $approvals['active_admin_count'];
        $usage = $platform->orgAttachmentUsage(Auth::guard('platform')->id(), $org);
        $this->attachmentUsage = $usage['ok'] ? ['used' => (int) $usage['used_bytes'], 'quota' => (int) config('panel.attachments_quota_bytes')] : null;
        $reviews = $platform->orgReviewUsage(Auth::guard('platform')->id(), $org);
        $this->reviewUsage = $reviews['ok'] ? array_intersect_key($reviews, array_flip(['mode', 'monthly_cap', 'month_count', 'month_tokens'])) : null;
        $messages = $platform->orgMessageUsage(Auth::guard('platform')->id(), $org);
        $this->messageUsage = $messages['ok'] ? array_intersect_key($messages, array_flip(['enabled', 'confirmation', 'reminder', 'turn', 'monthly_cap', 'month_sent'])) : null;
    }

    public function getHeading(): string
    {
        return '';
    }
}
