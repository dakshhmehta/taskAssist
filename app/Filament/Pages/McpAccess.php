<?php

namespace App\Filament\Pages;

use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Laravel\Passport\Token;

/**
 * A user's own MCP access: which apps are signed in, their public client ID,
 * and the token behind each one, with a revoke per row or all at once.
 */
class McpAccess extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationLabel = 'MCP access';

    protected static ?string $title = 'MCP access';

    protected static string $view = 'filament.pages.mcp-access';

    protected static bool $shouldRegisterNavigation = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(Token::query()->with('client')->where('user_id', auth()->id()))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('client.name')
                    ->label('App')
                    ->placeholder('Unnamed client'),
                TextColumn::make('client_id')
                    ->label('Client ID')
                    ->copyable()
                    ->tooltip('Public identifier: safe to share. The token behind it is the secret.'),
                TextColumn::make('name')
                    ->label('Token')
                    ->placeholder('OAuth session'),
                TextColumn::make('scopes')
                    ->label('Scopes')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => collect($state ?? [])->implode(', ')),
                TextColumn::make('status')
                    ->label('State')
                    ->badge()
                    ->state(fn (Token $record): string => $this->statusOf($record))
                    ->color(fn (string $state): string => match ($state) {
                        'Active' => 'success',
                        'Expired' => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('created_at')
                    ->label('Signed in')
                    ->dateTime('d M Y, H:i'),
                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->dateTime('d M Y, H:i')
                    ->placeholder('—'),
            ])
            ->actions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Token $record): bool => ! $record->revoked)
                    ->requiresConfirmation()
                    ->modalHeading('Revoke this token?')
                    ->modalDescription('The app loses access at once and has to sign in again.')
                    ->action(fn (Token $record) => $this->revokeToken($record)),
            ])
            ->headerActions([
                Action::make('revokeAll')
                    ->label('Revoke all')
                    ->icon('heroicon-o-shield-exclamation')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Every app signed in with your account loses access and must sign in again.')
                    ->visible(fn (): bool => Token::query()
                        ->where('user_id', auth()->id())
                        ->where('revoked', false)
                        ->exists())
                    ->action(fn () => $this->revokeAllTokens()),
            ])
            ->emptyStateHeading('No apps signed in')
            ->emptyStateDescription('When you connect Claude, Cursor or another MCP client with this account, it appears here.');
    }

    public function revokeToken(Token $token): void
    {
        if ($token->user_id !== auth()->id()) {
            return;
        }

        $token->revoke();
        $token->refreshToken?->revoke();

        Notification::make()
            ->title('Token revoked')
            ->success()
            ->send();
    }

    public function revokeAllTokens(): void
    {
        $tokens = Token::query()
            ->where('user_id', auth()->id())
            ->where('revoked', false)
            ->get();

        foreach ($tokens as $token) {
            $token->revoke();
            $token->refreshToken?->revoke();
        }

        Notification::make()
            ->title($tokens->count().' token'.($tokens->count() === 1 ? '' : 's').' revoked')
            ->success()
            ->send();
    }

    protected function statusOf(Token $token): string
    {
        if ($token->revoked) {
            return 'Revoked';
        }

        return $token->expires_at?->isPast() ? 'Expired' : 'Active';
    }
}
