<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\HomeBasicContent;
use App\Models\Journal;
use App\Models\WebsiteVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class HomeController extends Controller
{
    public function index()
    {
        return view('frontend.home');
    }

    public function content()
    {
        try {
            $content = HomeBasicContent::latest()->first();
            return response()->json(['status' => true, 'data' => $content]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch home content', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => 'Failed to fetch content.'], 500);
        }
    }

    public function journalsList()
    {
        try {
            $journals = Journal::where('is_active', 1)
                ->orderBy('sequence')
                ->get()
                ->map(function ($journal) {
                    $latestVolume = $journal->latestVolume()->first();
                    $latestIssue  = $journal->latestIssue()->first();

                    if ($latestVolume) {
                        $journal->volume        = $latestVolume->volume;
                        $journal->latest_volume = $latestVolume->published_date
                            ? \Carbon\Carbon::parse($latestVolume->published_date)->format('M Y')
                            : null;
                    }

                    if ($latestIssue) {
                        $journal->issue = $latestIssue->issue;
                    }

                    $data = $journal->toArray();
                    $data['cover_image_url'] = $journal->cover_image
                        ? asset('images/' . $journal->cover_image)
                        : asset('assets/home_page/hero_1.jpg');
                    return $data;
                });

            return response()->json(['status' => true, 'data' => $journals]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch journals', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => 'Failed to fetch journals.'], 500);
        }
    }

    public function announcementsList()
    {
        try {
            $announcements = Announcement::ordered()->get();
            return response()->json(['status' => true, 'data' => $announcements]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch announcements', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => 'Failed to fetch announcements.'], 500);
        }
    }

    public function latestArticles()
    {
        try {
            $publishedArticles = DB::table('submit_articles as sa')
                ->join('article_reviews as ar', 'ar.submit_article_id', '=', 'sa.id')
                ->leftJoin('journals as j', 'j.id', '=', 'sa.journal_id')
                ->where('ar.is_published', true)
                ->whereNull('sa.deleted_at')
                ->where('sa.is_hidden', false)
                ->orderByRaw('COALESCE(ar.published_at, ar.updated_at) DESC')
                ->select(
                    'sa.id',
                    'sa.uuid',
                    'sa.manuscript_title',
                    'sa.full_name',
                    'sa.journal_id',
                    'j.slug as journal_slug',
                    DB::raw('COALESCE(ar.published_at, ar.updated_at) as created_at')
                )
                ->limit(30)
                ->get();

            $latest = $publishedArticles->take(3)->values();

            $byYear = $publishedArticles
                ->groupBy(fn ($a) => \Carbon\Carbon::parse($a->created_at)->year)
                ->map(fn ($group) => $group->take(3)->values())
                ->sortKeysDesc();

            return response()->json([
                'status' => true,
                'data'   => [
                    'latest'  => $latest,
                    'by_year' => $byYear,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to fetch latest articles', ['error' => $e->getMessage()]);

            return response()->json(['status' => false, 'message' => 'Failed to fetch articles.'], 500);
        }
    }

    /**
     * Session-based visitor tracking.
     *
     * - Each page view is stored with the visitor's session_id (so the admin
     *   panel can group page views per session).
     * - The displayed count is the number of UNIQUE SESSIONS, not page hits.
     * - Reloading the same page within 30 minutes is not stored again.
     */
    public function visitorCount(Request $request): JsonResponse
    {
        try {
            // Needs the "web" middleware group (session). If the route is still
            // in api.php there is no session, so fall back to an IP+UA hash.
            $sessionId = $request->hasSession()
                ? $request->session()->getId()
                : md5($request->ip() . '|' . $request->userAgent());

            // Page being viewed: sent by JS (?page=), else the Referer header.
            $page = $request->query('page')
                ?: $request->headers->get('referer')
                ?: $request->fullUrl();
            $page = mb_substr((string) $page, 0, 2000);

            $alreadyLogged = WebsiteVisitor::where('session_id', $sessionId)
                ->where('url', $page)
                ->where('created_at', '>=', now()->subMinutes(30))
                ->exists();

            if (! $alreadyLogged) {
                WebsiteVisitor::create([
                    'session_id' => $sessionId,
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'url'        => $page,
                    'referrer'   => mb_substr((string) $request->query('ref', ''), 0, 2000) ?: null,
                    'user_id'    => auth()->id(), // null for guests
                ]);
            }

            // Unique sessions + old rows that have no session_id (counted once each)
            $count = WebsiteVisitor::whereNotNull('session_id')->distinct()->count('session_id')
                   + WebsiteVisitor::whereNull('session_id')->count();

            return response()->json([
                'status' => true,
                'data'   => ['count' => $count],
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log visitor / fetch count', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => 'Failed to fetch visitor count.'], 500);
        }
    }
}