<?php

namespace App\Traits;

/**
 * Archive is the team's word for the ignore flag: an archived domain or
 * hosting stays in the database but drops out of renewal reminders, the
 * active lists and the invoice pickers, because excludeIgnored() already
 * covers every one of those.
 *
 * A remark is stored with the archive so the reason is readable, and a record
 * that shows up in the ResellerClub sync is live again, so the archive ends
 * on its own.
 */
trait ArchivableTrait
{
    use IgnorableTrait;

    public function archive(?string $remark = null): void
    {
        $this->ignored_at = now();
        $this->ignored_remark = $remark;

        $this->save();
    }

    public function unarchive(): void
    {
        $this->ignored_at = null;
        $this->ignored_remark = null;

        $this->save();
    }

    public function isArchived(): bool
    {
        return $this->ignored_at !== null;
    }

    /**
     * Clear the archive because the record came back from the portal. The
     * attributes are only set; the caller saves them with the sync's own save
     * so one row still writes once. Returns true when a save is now needed for
     * the archive alone.
     */
    public function unarchiveOnSync(): bool
    {
        if (! $this->isArchived()) {
            return false;
        }

        $this->ignored_at = null;
        $this->ignored_remark = null;

        return true;
    }
}
