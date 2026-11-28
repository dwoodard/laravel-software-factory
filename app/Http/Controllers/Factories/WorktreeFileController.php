<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Operations\Actor;
use App\Operations\FactoryOperations;
use App\Operations\OperationException;
use App\Workspaces\WorkingCopy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * One file from an agent's worktree, as it is now, for a person to look at in the focus pane. Pictures are served as
 * pictures, readable text as plain text, and anything else as a download. A project owner may save an edited text file. Whatever the file holds, the browser is told
 * to run nothing from it: an SVG or HTML file an agent wrote can never act as the app.
 */
class WorktreeFileController extends Controller
{
    /** Files larger than this are not served. */
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** @var array<string, string> pictures a browser draws, by extension */
    private const PICTURES = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'avif' => 'image/avif', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml',
    ];

    public function show(Request $request, FactoryInstance $factory, Agent $agent): BinaryFileResponse
    {
        Gate::authorize('view', $factory);
        $data = $request->validate(['path' => 'required|string|max:1000']);
        $copy = WorkingCopy::forAgent($agent);
        abort_unless($agent->worksInOwnCopy() && $copy->exists(), 404);

        try {
            $file = $copy->fileToRead($data['path']);
        } catch (OperationException $e) {
            abort($e->reason === 'denied' ? 403 : 404, $e->getMessage());
        }
        abort_if(filesize($file) > self::MAX_BYTES, 413, 'That file is too large to show here.');

        $type = self::PICTURES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? (self::isText($file) ? 'text/plain; charset=utf-8' : 'application/octet-stream');
        $download = $type === 'application/octet-stream' || $request->boolean('download');

        return response()->file($file, [
            'Content-Type' => $type,
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.addcslashes(basename($file), '"\\').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, no-store',
            // What the editor sends back on save, so a file that changed in the meantime is not overwritten.
            'X-Content-Sha1' => (string) sha1_file($file),
        ]);
    }

    /** A project owner saves a text file they edited. It is written into the agent's worktree, uncommitted. */
    public function update(Request $request, FactoryInstance $factory, Agent $agent): JsonResponse
    {
        Gate::authorize('update', $factory);
        $data = $request->validate([
            'path' => 'required|string|max:1000',
            'content' => 'present|nullable|string|max:'.WorkingCopy::MAX_WRITE_BYTES,
            'was' => 'required|string|size:40',
        ]);

        try {
            $result = FactoryOperations::for($factory)->worktreeFileSave(Actor::human($request->user()), $agent, $data['path'], (string) ($data['content'] ?? ''), $data['was']);
        } catch (OperationException $e) {
            return response()->json(['message' => $e->getMessage()], match ($e->reason) {
                'denied' => 403, 'not_found' => 404, default => 422,
            });
        }

        return response()->json($result);
    }

    /** Text has no zero bytes and reads as UTF-8, judged by its first part. */
    private static function isText(string $file): bool
    {
        $head = (string) file_get_contents($file, false, null, 0, 8192);

        // The cut drops a character split at the end of the sample, so only bytes that are wrong in themselves count.
        return ! str_contains($head, "\0") && mb_check_encoding(mb_strcut($head, 0, strlen($head), 'UTF-8'), 'UTF-8');
    }
}
