<x-filament-panels::page>
    <div class="rounded-lg bg-gray-50 p-4 text-sm text-gray-600 dark:bg-white/5 dark:text-gray-300">
        <p class="font-medium text-gray-900 dark:text-white">Apps signed in with your account</p>
        <p class="mt-1">
            Each row is one app holding a live token for the MCP server. The
            <strong>client ID</strong> is public and safe to share; the token behind it is the secret.
            Revoke a row and that app has to sign in again.
        </p>
    </div>

    @unless (auth()->user()->mcp_enabled)
        <div class="rounded-lg bg-warning-50 p-4 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
            MCP access is off for your account, so every call is refused even with a live token.
            Switch it on in your profile to use these apps again.
        </div>
    @endunless

    {{ $this->table }}
</x-filament-panels::page>
