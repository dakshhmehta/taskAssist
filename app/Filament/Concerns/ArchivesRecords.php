<?php

namespace App\Filament\Concerns;

use Filament\Actions;
use Filament\Forms;

/**
 * The Archive / Unarchive pair for a Domain or Hosting record screen. One
 * definition so the view and edit screens cannot drift apart.
 */
trait ArchivesRecords
{
    protected function archiveHeaderActions(): array
    {
        return [
            Actions\Action::make('archive')
                ->label('Archive')
                ->icon('heroicon-o-archive-box')
                ->color('danger')
                ->form([
                    Forms\Components\Textarea::make('remark')
                        ->label('Remark')
                        ->helperText('Why this record is being archived. Kept with the record.')
                        ->required()
                        ->rows(3)
                        ->maxLength(500),
                ])
                ->action(fn (array $data) => $this->record->archive($data['remark']))
                ->visible(fn () => ! $this->record->isArchived()),

            Actions\Action::make('unarchive')
                ->label('Unarchive')
                ->icon('heroicon-o-archive-box-arrow-down')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Unarchive this record?')
                ->modalDescription('It returns to the active lists and the renewal reminders. The archive remark is cleared.')
                ->action(fn () => $this->record->unarchive())
                ->visible(fn () => $this->record->isArchived()),
        ];
    }
}
