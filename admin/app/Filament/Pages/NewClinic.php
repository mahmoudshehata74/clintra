<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

final class NewClinic extends Page
{
    protected string $view = 'pages.new-clinic';

    protected static ?string $title = 'عيادة جديدة';

    protected static ?string $slug = 'new-clinic';

    public static function canAccess(): bool
    {
        return AdminLog::canAccess();
    }

    public function getHeading(): string
    {
        return '';
    }
}
