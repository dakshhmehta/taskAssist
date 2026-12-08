<?php

namespace App\Filament\Pages;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Auth\EditProfile;

class Profile extends EditProfile
{
    /**
     * @return array<int | string, string | \Filament\Forms\Form>
     */
    protected function getForms(): array
    {
        return [
            'form' => $this->form(
                $this->makeForm()
                    ->schema([
                        FileUpload::make('avatar_path')
                            ->label('Profile photo')
                            ->avatar()
                            ->image()
                            ->imageEditor()
                            ->maxSize(2048),
                        $this->getNameFormComponent(),
                        $this->getEmailFormComponent(),
                        Toggle::make('mcp_enabled')
                            ->label('Enable MCP access')
                            ->helperText('Lets you sign in to the MCP server from Claude, Cursor or another MCP client using OAuth.')
                            ->disabled(fn () => (bool) $this->getUser()->is_disabled),
                        $this->getPasswordFormComponent(),
                        $this->getPasswordConfirmationFormComponent(),
                    ])
                    ->operation('edit')
                    ->model($this->getUser())
                    ->statePath('data')
                    ->inlineLabel(! static::isSimple()),
            ),
        ];
    }
}
