<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A vendor receipt or quote behind the cost of a job-sheet item. Its bytes live on the ATTACHMENT_DISK (AttachmentStorage). */
class JobOrderItemAttachment extends BaseModel
{
    protected $fillable = ['job_order_item_id', 'file_path', 'file_name', 'mime_type', 'size', 'uploaded_by'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(JobOrderItem::class, 'job_order_item_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * A receipt shows the cost behind an item, so it is opened by a role that sees costs or by the person who uploaded it. The one
     * rule the download endpoint enforces and the list tells the SPA about (`can_download`), so a button is never offered that the
     * server would refuse.
     */
    public function openableBy(?User $user, bool $seesCosts): bool
    {
        $uploader = $this->uploaded_by !== null && $user !== null && (int) $this->uploaded_by === (int) $user->id;

        return $uploader || $seesCosts;
    }

    /**
     * What an answer says about the file: its name and size, never its stored path. `$canDownload` adds the flag where the caller is known.
     *
     * @return array<string, mixed>
     */
    public function summary(?bool $canDownload = null): array
    {
        $summary = ['id' => $this->id, 'file_name' => $this->file_name, 'size' => $this->size, 'created_at' => $this->created_at];

        return $canDownload === null ? $summary : [...$summary, 'can_download' => $canDownload];
    }

    /** What the trail says about a file: its name and size, never its stored path. @return array<string, mixed> */
    public function auditProperties(): array
    {
        return ['file_name' => $this->file_name, 'size' => $this->size, 'job_order_item_id' => $this->job_order_item_id];
    }
}
