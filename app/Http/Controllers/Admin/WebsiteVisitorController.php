<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WebsiteVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WebsiteVisitorController extends Controller
{
    /**
     * List visitors.
     *
     * Default: one row per session (session_id) with page-view count and
     * first/last visit. Pass ?view=hits to get the old one-row-per-hit list.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        try {
            $perPage = min((int) ($request->per_page ?? 20), 100);
            $search  = $request->search;

            $base = WebsiteVisitor::query()
                ->when($search, function ($query, $search) {
                    // Grouped so the ORs don't escape other conditions
                    $query->where(function ($q) use ($search) {
                        $q->where('ip_address', 'like', "%{$search}%")
                          ->orWhere('url', 'like', "%{$search}%")
                          ->orWhere('user_agent', 'like', "%{$search}%")
                          ->orWhere('session_id', 'like', "%{$search}%");
                    });
                });

            // Summary cards: unique sessions vs. total page views
            $summary = (clone $base)
                ->selectRaw('COUNT(DISTINCT session_id) as total_sessions, COUNT(*) as total_page_views')
                ->first();

            if ($request->query('view') === 'hits') {
                $visitors = (clone $base)->latest()->paginate($perPage);
            } else {
                $visitors = (clone $base)
                    ->selectRaw('
                        MIN(id)         as id,
                        session_id,
                        MIN(ip_address) as ip_address,
                        MIN(user_agent) as user_agent,
                        MAX(user_id)    as user_id,
                        MIN(referrer)   as referrer,
                        COUNT(*)        as page_views,
                        MIN(created_at) as first_visit,
                        MAX(created_at) as last_visit
                    ')
                    ->groupBy('session_id')
                    ->orderByDesc('last_visit')
                    ->paginate($perPage);
            }

            return response()->json([
                'success' => true,
                'summary' => $summary,
                'data'    => $visitors,
            ]);
        } catch (\Throwable $e) {
            return $this->fail('WebsiteVisitor adminIndex failed', $e);
        }
    }

    /**
     * Show one visitor row plus every page viewed in the same session.
     */
    public function show(string $id): JsonResponse
    {
        try {
            $visitor = WebsiteVisitor::findOrFail($id);

            $pages = $visitor->session_id
                ? WebsiteVisitor::where('session_id', $visitor->session_id)
                    ->orderBy('created_at')
                    ->get(['id', 'url', 'referrer', 'created_at'])
                : collect([$visitor->only(['id', 'url', 'referrer', 'created_at'])]);

            return response()->json([
                'success' => true,
                'data'    => [
                    'visitor'    => $visitor,
                    'page_views' => $pages->count(),
                    'pages'      => $pages,
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->fail('WebsiteVisitor show failed', $e);
        }
    }

    /**
     * Delete the whole session (all its hits), since the list shows sessions.
     */
    public function destroy(string $id): JsonResponse
    {
        try {
            $visitor = WebsiteVisitor::findOrFail($id);

            $deleted = DB::transaction(function () use ($visitor) {
                if ($visitor->session_id) {
                    return WebsiteVisitor::where('session_id', $visitor->session_id)->delete();
                }

                $visitor->delete();
                return 1;
            });

            return response()->json([
                'success' => true,
                'message' => "Visitor session deleted ({$deleted} record(s)).",
            ]);
        } catch (\Throwable $e) {
            return $this->fail('WebsiteVisitor destroy failed', $e);
        }
    }

    private function fail(string $context, \Throwable $e): JsonResponse
    {
        Log::error("{$context}: " . $e->getMessage(), ['exception' => $e]);

        return response()->json([
            'success' => false,
            // Only expose details when APP_DEBUG=true
            'message' => config('app.debug') ? $e->getMessage() : 'Something went wrong.',
        ], 500);
    }
}