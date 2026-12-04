<?php

namespace App\Http\Controllers;

final class PanelHomeController
{
    public function __invoke()
    {
        return redirect()->route('filament.admin.pages.admin-log');
    }
}
