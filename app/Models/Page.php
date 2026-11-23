<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    protected $guarded = [];

    protected $hidden = ['botcake_token', 'pancake_token'];

    protected function casts(): array
    {
        return [
            'botcake_token' => 'encrypted',
            'pancake_token' => 'encrypted',
            'active' => 'boolean',
        ];
    }

    public function getAvatarUrlAttribute(): string
    {
        return kpi_page_avatar($this->fb_page_id);
    }

    public function users(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(User::class, 'page_user')->withTimestamps();
    }

    /**
     * Keep pages.team 100% synced with the actual active Accounts assigned via page_user,
     * so deleting/renaming an account or clicking Assign Pages updates Top-Bar Teams & Pages & Tokens automatically.
     */
    public static function syncTeamsFromAccounts(): void
    {
        $pages = self::with(['users' => fn ($q) => $q->where('users.is_active', true)->orderBy('users.name')->select('users.id', 'users.name')])->get();
        foreach ($pages as $page) {
            $names = $page->users->pluck('name')->map(fn ($n) => trim((string) $n))->filter()->unique()->values()->implode(', ');
            $computed = $names !== '' ? substr($names, 0, 191) : null;
            if ($page->team !== $computed) {
                $page->team = $computed;
                $page->saveQuietly();
            }
        }
    }
}
