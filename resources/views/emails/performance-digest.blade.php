<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>The Lens — {{ $report['period_label'] ?? 'Weekly' }} Performance Digest</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f1ed; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; color:#1c1917;">
    @php
        $metrics = $report['metrics'] ?? [];
        $deltas = $report['deltas'] ?? [];
        $topArticles = $report['top_articles'] ?? [];
        $bestCategory = $report['best_category'] ?? null;
        $recipientName = $recipient->full_name ?? 'Executive Officer';

        $formatDelta = function (string $key) use ($deltas): array {
            $item = $deltas[$key] ?? ['diff' => 0, 'percent' => 0, 'direction' => 'flat'];
            $dir = $item['direction'] ?? 'flat';
            $pct = $item['percent'] ?? 0;
            if ($dir === 'up') {
                return ['text' => '▲ +' . number_format((float) $pct, 1) . '%', 'color' => '#166534', 'bg' => '#dcfce7'];
            }
            if ($dir === 'down') {
                return ['text' => '▼ ' . number_format((float) $pct, 1) . '%', 'color' => '#991b1b', 'bg' => '#fee2e2'];
            }
            return ['text' => '— 0.0%', 'color' => '#57534e', 'bg' => '#f5f5f4'];
        };
    @endphp

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#f4f1ed; padding:28px 14px;">
        <tr>
            <td align="center">
                <table role="presentation" width="620" cellspacing="0" cellpadding="0" border="0" style="max-width:620px; width:100%; background-color:#ffffff; border-radius:14px; overflow:hidden; border:1px solid #e7e2dc;">

                    <!-- Editorial Maroon Header -->
                    <tr>
                        <td style="background-color:#5c0a18; padding:28px 32px; color:#ffffff;">
                            <div style="font-family:Georgia, 'Times New Roman', serif; font-size:22px; font-weight:700; letter-spacing:-0.01em; color:#ffffff;">
                                The Lens Publication
                            </div>
                            <div style="margin-top:6px; font-size:15px; font-weight:600; color:#f9e6b3;">
                                {{ $report['period_label'] ?? 'Weekly' }} Performance Digest · {{ $report['range_label'] ?? '' }}
                            </div>
                            <div style="margin-top:4px; font-size:12px; color:rgba(255,255,255,0.78);">
                                Prepared for {{ $recipientName }} ({{ $recipient->role?->role_name ?? 'Executive Board' }})
                            </div>
                        </td>
                    </tr>

                    <!-- Summary Metrics Grid -->
                    <tr>
                        <td style="padding:26px 32px 12px 32px;">
                            <div style="font-size:13px; font-weight:700; color:#44403c; margin-bottom:14px;">
                                Publication &amp; Engagement Summary (vs. {{ $report['comparison_label'] ?? 'previous period' }})
                            </div>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    @php $dPub = $formatDelta('articles_published'); @endphp
                                    <td width="33%" style="padding:0 6px 12px 0; vertical-align:top;">
                                        <div style="border:1px solid #e7e2dc; border-radius:10px; padding:12px 14px; background-color:#faf9f7;">
                                            <div style="font-size:11px; color:#78716c; font-weight:600;">Articles Published</div>
                                            <div style="font-size:22px; font-weight:800; color:#1c1917; margin:4px 0;">{{ number_format((int) ($metrics['articles_published'] ?? 0)) }}</div>
                                            <span style="display:inline-block; font-size:10px; font-weight:700; padding:2px 6px; border-radius:999px; color:{{ $dPub['color'] }}; background-color:{{ $dPub['bg'] }};">{{ $dPub['text'] }}</span>
                                        </div>
                                    </td>
                                    @php $dViews = $formatDelta('views'); @endphp
                                    <td width="34%" style="padding:0 6px 12px 6px; vertical-align:top;">
                                        <div style="border:1px solid #e7e2dc; border-radius:10px; padding:12px 14px; background-color:#faf9f7;">
                                            <div style="font-size:11px; color:#78716c; font-weight:600;">Total Views</div>
                                            <div style="font-size:22px; font-weight:800; color:#5c0a18; margin:4px 0;">{{ number_format((int) ($metrics['views'] ?? 0)) }}</div>
                                            <span style="display:inline-block; font-size:10px; font-weight:700; padding:2px 6px; border-radius:999px; color:{{ $dViews['color'] }}; background-color:{{ $dViews['bg'] }};">{{ $dViews['text'] }}</span>
                                        </div>
                                    </td>
                                    @php $dEng = $formatDelta('engagement_rate'); @endphp
                                    <td width="33%" style="padding:0 0 12px 6px; vertical-align:top;">
                                        <div style="border:1px solid #e7e2dc; border-radius:10px; padding:12px 14px; background-color:#faf9f7;">
                                            <div style="font-size:11px; color:#78716c; font-weight:600;">Engagement Rate</div>
                                            <div style="font-size:22px; font-weight:800; color:#1c1917; margin:4px 0;">{{ number_format((float) ($metrics['engagement_rate'] ?? 0), 2) }}%</div>
                                            <span style="display:inline-block; font-size:10px; font-weight:700; padding:2px 6px; border-radius:999px; color:{{ $dEng['color'] }}; background-color:{{ $dEng['bg'] }};">{{ $dEng['text'] }}</span>
                                        </div>
                                    </td>
                                </tr>
                                <tr>
                                    @php $dLikes = $formatDelta('likes'); @endphp
                                    <td width="33%" style="padding:0 6px 12px 0; vertical-align:top;">
                                        <div style="border:1px solid #e7e2dc; border-radius:10px; padding:12px 14px; background-color:#ffffff;">
                                            <div style="font-size:11px; color:#78716c; font-weight:600;">Likes</div>
                                            <div style="font-size:18px; font-weight:700; color:#1c1917; margin:4px 0;">{{ number_format((int) ($metrics['likes'] ?? 0)) }}</div>
                                            <span style="display:inline-block; font-size:10px; font-weight:700; padding:2px 6px; border-radius:999px; color:{{ $dLikes['color'] }}; background-color:{{ $dLikes['bg'] }};">{{ $dLikes['text'] }}</span>
                                        </div>
                                    </td>
                                    @php $dShares = $formatDelta('shares'); @endphp
                                    <td width="34%" style="padding:0 6px 12px 6px; vertical-align:top;">
                                        <div style="border:1px solid #e7e2dc; border-radius:10px; padding:12px 14px; background-color:#ffffff;">
                                            <div style="font-size:11px; color:#78716c; font-weight:600;">Shares</div>
                                            <div style="font-size:18px; font-weight:700; color:#1c1917; margin:4px 0;">{{ number_format((int) ($metrics['shares'] ?? 0)) }}</div>
                                            <span style="display:inline-block; font-size:10px; font-weight:700; padding:2px 6px; border-radius:999px; color:{{ $dShares['color'] }}; background-color:{{ $dShares['bg'] }};">{{ $dShares['text'] }}</span>
                                        </div>
                                    </td>
                                    @php $dFavs = $formatDelta('favorites'); @endphp
                                    <td width="33%" style="padding:0 0 12px 6px; vertical-align:top;">
                                        <div style="border:1px solid #e7e2dc; border-radius:10px; padding:12px 14px; background-color:#ffffff;">
                                            <div style="font-size:11px; color:#78716c; font-weight:600;">Reader Favorites</div>
                                            <div style="font-size:18px; font-weight:700; color:#1c1917; margin:4px 0;">{{ number_format((int) ($metrics['favorites'] ?? 0)) }}</div>
                                            <span style="display:inline-block; font-size:10px; font-weight:700; padding:2px 6px; border-radius:999px; color:{{ $dFavs['color'] }}; background-color:{{ $dFavs['bg'] }};">{{ $dFavs['text'] }}</span>
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Editorial Highlights -->
                    <tr>
                        <td style="padding:6px 32px 18px 32px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e7e2dc; border-radius:10px; background-color:#fdf8f6;">
                                <tr>
                                    <td width="50%" style="padding:14px 16px; border-right:1px solid #e7e2dc;">
                                        <div style="font-size:11px; font-weight:700; color:#78716c;">Top Category</div>
                                        <div style="font-size:15px; font-weight:700; color:#5c0a18; margin-top:4px;">
                                            {{ $bestCategory['name'] ?? 'No activity recorded' }}
                                        </div>
                                        @if($bestCategory)
                                            <div style="font-size:12px; color:#57534e; margin-top:2px;">
                                                {{ number_format((int) $bestCategory['views']) }} views across {{ number_format((int) $bestCategory['article_count']) }} stories
                                            </div>
                                        @endif
                                    </td>
                                    <td width="50%" style="padding:14px 16px;">
                                        <div style="font-size:11px; font-weight:700; color:#78716c;">Pending Staffer Submissions</div>
                                        <div style="font-size:15px; font-weight:700; color:#1c1917; margin-top:4px;">
                                            {{ number_format((int) ($metrics['pending_submissions'] ?? 0)) }} awaiting editorial review
                                        </div>
                                        <div style="font-size:12px; color:#57534e; margin-top:2px;">
                                            Review queue in Officer Portal
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Top Articles Table -->
                    <tr>
                        <td style="padding:6px 32px 24px 32px;">
                            <div style="font-size:13px; font-weight:700; color:#44403c; margin-bottom:10px;">
                                Top Performing Articles
                            </div>

                            @if(count($topArticles) > 0)
                                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border:1px solid #e7e2dc; border-radius:10px; overflow:hidden;">
                                    <tr style="background-color:#faf9f7;">
                                        <th align="left" style="padding:9px 12px; font-size:11px; font-weight:700; color:#57534e; border-bottom:1px solid #e7e2dc;">Article</th>
                                        <th align="right" style="padding:9px 10px; font-size:11px; font-weight:700; color:#57534e; border-bottom:1px solid #e7e2dc;">Views</th>
                                        <th align="right" style="padding:9px 10px; font-size:11px; font-weight:700; color:#57534e; border-bottom:1px solid #e7e2dc;">Likes</th>
                                        <th align="right" style="padding:9px 12px; font-size:11px; font-weight:700; color:#57534e; border-bottom:1px solid #e7e2dc;">Favs</th>
                                    </tr>
                                    @foreach($topArticles as $idx => $art)
                                        <tr>
                                            <td style="padding:10px 12px; border-bottom:1px solid #f0ece6;">
                                                <div style="font-size:13px; font-weight:600; color:#1c1917;">
                                                    {{ $idx + 1 }}. {{ $art['title'] }}
                                                </div>
                                                <div style="font-size:11px; color:#78716c; margin-top:2px;">
                                                    {{ $art['category'] }} · {{ $art['author'] }}
                                                </div>
                                            </td>
                                            <td align="right" style="padding:10px; font-size:12px; font-weight:700; color:#5c0a18; border-bottom:1px solid #f0ece6; white-space:nowrap;">{{ number_format((int) ($art['views'] ?? 0)) }}</td>
                                            <td align="right" style="padding:10px; font-size:12px; color:#44403c; border-bottom:1px solid #f0ece6; white-space:nowrap;">{{ number_format((int) ($art['likes'] ?? 0)) }}</td>
                                            <td align="right" style="padding:10px 12px; font-size:12px; color:#44403c; border-bottom:1px solid #f0ece6; white-space:nowrap;">{{ number_format((int) ($art['favorites'] ?? 0)) }}</td>
                                        </tr>
                                    @endforeach
                                </table>
                            @else
                                <div style="padding:16px; border:1px solid #e7e2dc; border-radius:10px; font-size:13px; color:#78716c;">
                                    No published articles recorded yet for this window.
                                </div>
                            @endif

                            <div style="margin-top:22px; text-align:center;">
                                <a href="{{ $report['dashboard_url'] ?? '#' }}" style="display:inline-block; background-color:#5c0a18; color:#ffffff; text-decoration:none; padding:12px 24px; border-radius:8px; font-size:13px; font-weight:700;">
                                    Open Officer Analytics Dashboard
                                </a>
                            </div>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="padding:16px 32px; background-color:#faf9f7; border-top:1px solid #e7e2dc; text-align:center; font-size:11px; color:#78716c;">
                            The Lens Official Student Publication · Polytechnic University of the Philippines – Biñan Campus<br>
                            Generated {{ $report['generated_at'] ?? '' }} via Automated Publication Analytics
                        </td>
                    </tr>

                </table>
            </td>
        </tr>
    </table>
</body>
</html>
