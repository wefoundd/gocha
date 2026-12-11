<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Conversation;

/** One pipeline job for one conversation: what it may still spend and what it left undone. */
final class AiPipelineRun
{
    private int $calls = 0;

    private int $progress = 0;

    private bool $unfinished = false;

    private int $deferSeconds = 0;

    public function __construct(
        public readonly Conversation $conversation,
        public readonly string $correlationId,
        private readonly int $maxCalls,
        private readonly float $deadline,
    ) {}

    /** False when the job used up its calls or its time. */
    public function canCall(): bool
    {
        return $this->calls < $this->maxCalls && microtime(true) < $this->deadline;
    }

    public function countCall(): void
    {
        $this->calls++;
    }

    public function calls(): int
    {
        return $this->calls;
    }

    /** Something useful was produced (Catch Up: a brief was written). */
    public function madeProgress(): void
    {
        $this->progress++;
    }

    public function progress(): int
    {
        return $this->progress;
    }

    /**
     * A follow-up job is worth queueing: work was deliberately put off
     * (deferFor), or work was left because the job ran out of calls or time
     * while it was getting things done. A run that only failed queues nothing:
     * the failures would repeat (docs/design/ai-pipeline.md section 3).
     */
    public function wantsFollowUp(): bool
    {
        return $this->deferSeconds > 0 || ($this->unfinished && $this->progress > 0);
    }

    /** Work is left for a follow-up job. */
    public function leaveRest(): void
    {
        $this->unfinished = true;
    }

    /** Work is left that should not run before $seconds have passed. */
    public function deferFor(int $seconds): void
    {
        $this->unfinished = true;
        $this->deferSeconds = max($this->deferSeconds, $seconds);
    }

    public function unfinished(): bool
    {
        return $this->unfinished;
    }

    public function deferSeconds(): int
    {
        return $this->deferSeconds;
    }
}
