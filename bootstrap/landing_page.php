<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Render the public Oasis Calls conversion landing page.
 * Inspired by clean modern East African SaaS & design studios (deep marine navy + airy light sections,
 * crisp Problem & Solution focus, Google Play download CTA, live dashboard mockup, and dynamic TZS pricing).
 */
function renderOasisLandingPage(PortalEngine $engine, ?array $currentUser = null): void
{
    $plans = $engine->getActiveSubscriptionPlans();
    $isLoggedIn = is_array($currentUser);
    $dashboardHref = $isLoggedIn
        ? (oasisIsSuperAdmin($currentUser) ? '/?tab=sa_overview' : '/?tab=summary')
        : '/login';
    $playStoreUrl = 'https://play.google.com/store/apps/details?id=tz.co.oasistech.callsanalyzer';
    ?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Oasis Calls — Business Call Analytics, Dual-SIM Sync &amp; Missed Call Recovery</title>
    <meta name="description" content="Stop losing customers to untracked phone calls. Sync every staff Android SIM call to one live cloud dashboard in 30 seconds — with zero PBX hardware.">
    <link rel="manifest" href="/manifest.json?v=4">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Oasis Calls">
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=4">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=4">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=4">
    <link rel="shortcut icon" href="/favicon.ico?v=4">
    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=4">
    <meta name="theme-color" content="#061826">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .oasis-dot-grid {
            background-image: radial-gradient(rgba(56, 189, 248, 0.14) 1px, transparent 1px);
            background-size: 26px 26px;
        }
        .oasis-light-grid {
            background-image: radial-gradient(rgba(6, 24, 38, 0.06) 1px, transparent 1px);
            background-size: 24px 24px;
        }
        .oasis-hero-glow {
            background:
                radial-gradient(60% 50% at 75% 15%, rgba(41, 182, 246, 0.22) 0%, rgba(6, 24, 38, 0) 70%),
                radial-gradient(45% 45% at 15% 85%, rgba(244, 127, 22, 0.14) 0%, rgba(6, 24, 38, 0) 70%),
                #061826;
        }
        .oasis-wordmark-outline {
            -webkit-text-stroke: 1.5px rgba(56, 189, 248, 0.18);
            color: transparent;
        }
    </style>
</head>
<body class="bg-[#F6F9FC] text-[#0B1F2E] selection:bg-[#29B6F6]/30 selection:text-[#061826]">

    <!-- Floating Glass-Pill Sticky Navigation (Inspired by chdesigns.co.tz & notify.africa) -->
    <header class="fixed top-0 inset-x-0 z-50 px-4 sm:px-6 pt-4">
        <div class="max-w-6xl mx-auto rounded-full bg-[#061826]/85 backdrop-blur-xl border border-white/10 shadow-xl shadow-black/20 px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
            <a href="/" class="flex items-center gap-2.5 shrink-0">
                <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-9 h-9 rounded-xl shadow-sm">
                <div class="leading-tight">
                    <span class="block text-sm font-extrabold tracking-tight text-white">Oasis <span class="text-[#38BDF8]">Calls</span></span>
                    <span class="hidden sm:block text-[10px] font-medium text-slate-400">by Oasis Technologies</span>
                </div>
            </a>

            <nav class="hidden md:flex items-center gap-7 text-xs font-semibold text-slate-300">
                <a href="#problem" class="hover:text-white transition">The Problem</a>
                <a href="#solution" class="hover:text-white transition">Solution</a>
                <a href="#how-it-works" class="hover:text-white transition">How It Works</a>
                <a href="#pricing" class="hover:text-white transition">Pricing</a>
                <a href="<?= htmlspecialchars($playStoreUrl) ?>" target="_blank" rel="noopener" class="text-[#38BDF8] hover:text-sky-300 transition">Get App</a>
            </nav>

            <!-- Grouped Right Pill CTA -->
            <div class="flex items-center gap-1.5 rounded-full bg-white/5 border border-white/10 p-1">
                <?php if ($isLoggedIn): ?>
                    <a href="<?= htmlspecialchars($dashboardHref) ?>"
                       class="px-4 py-2 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-xs font-extrabold transition">
                        Open Dashboard &rarr;
                    </a>
                <?php else: ?>
                    <a href="/login"
                       class="px-3.5 py-2 rounded-full text-xs font-semibold text-slate-200 hover:text-white transition">
                        Sign In
                    </a>
                    <a href="/register"
                       class="px-4 py-2 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-xs font-extrabold shadow-sm transition">
                        Start Free
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- 1. HERO SECTION (Deep Marine Navy + Radial Glow + Live Dashboard Preview + Google Play Button) -->
    <section class="relative oasis-hero-glow oasis-dot-grid text-white pt-32 sm:pt-36 pb-20 sm:pb-28 overflow-hidden">
        <div class="max-w-6xl mx-auto px-5 sm:px-6 relative z-10">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-12 items-center">
                <!-- Left Copy -->
                <div class="lg:col-span-7 space-y-6">
                    <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-white/5 border border-[#38BDF8]/30 text-[11px] font-bold tracking-wider uppercase text-[#38BDF8]">
                        <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                        Built for Sales, Reception &amp; Support Teams
                    </div>

                    <h1 class="text-4xl sm:text-5xl lg:text-[56px] font-extrabold tracking-tight leading-[1.08] text-white">
                        Stop Losing Customers to <span class="text-[#38BDF8]">Untracked</span> Business Calls.
                    </h1>

                    <p class="text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl">
                        Every missed call on a staff phone is lost revenue you never see. <strong class="text-white font-semibold">Oasis Calls</strong> turns your team's existing Android SIM phones into a real-time cloud call dashboard — with zero PBX boxes or hardware.
                    </p>

                    <!-- Primary Action Row: Start Free + Authentic Google Play Store Download Button -->
                    <div class="flex flex-wrap items-center gap-3.5 pt-2">
                        <a href="<?= $isLoggedIn ? htmlspecialchars($dashboardHref) : '/register' ?>"
                           class="inline-flex items-center gap-2 px-7 py-3.5 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-sm font-extrabold shadow-lg shadow-sky-500/25 transition">
                            <span><?= $isLoggedIn ? 'Go to Dashboard' : 'Start Free Workspace' ?></span>
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M5 12h14"/><path d="M12 5l7 7-7 7"/></svg>
                        </a>

                        <!-- Google Play Store Download Button -->
                        <a href="<?= htmlspecialchars($playStoreUrl) ?>" target="_blank" rel="noopener"
                           class="inline-flex items-center gap-3 px-5 py-2.5 rounded-full bg-black/70 hover:bg-black border border-white/25 hover:border-[#38BDF8]/60 text-white shadow-lg transition group">
                            <svg class="w-6 h-6 shrink-0" viewBox="0 0 512 512" aria-hidden="true">
                                <path fill="#00D2FF" d="M32.5 28.4C26.7 34.5 23.3 44 23.3 56.3v399.4c0 12.3 3.4 21.8 9.2 27.9l1.5 1.4 223.7-223.7v-5.3L34 27l-1.5 1.4z"/>
                                <path fill="#00F076" d="M332.3 336l-74.6-74.7v-5.3l74.6-74.7 1.7 1 88.4 50.2c25.2 14.3 25.2 37.8 0 52.1l-88.4 50.2-1.7 1.2z"/>
                                <path fill="#FF3A44" d="M334 334.8L257.7 258.6 32.5 483.8c8.3 8.8 22 9.9 37.6 1.1L334 334.8z"/>
                                <path fill="#FFC900" d="M334 182.3L70.1 32.2C54.5 23.4 40.8 24.5 32.5 33.3l225.2 225.3L334 182.3z"/>
                            </svg>
                            <span class="text-left leading-tight">
                                <span class="block text-[9px] uppercase tracking-wider text-slate-300 font-semibold">Get it on</span>
                                <span class="block text-sm font-bold text-white group-hover:text-[#38BDF8] transition">Google Play</span>
                            </span>
                        </a>
                    </div>

                    <p class="text-xs text-slate-400">
                        Free to get started • Pair phones via QR code or 6-digit code in 30 seconds • Works with Vodacom, Airtel, Yas, Halotel &amp; Safaricom SIMs.
                    </p>
                </div>

                <!-- Right Live Product Preview Card (CH Designs / Notify Africa Style) -->
                <div class="lg:col-span-5">
                    <div class="rounded-3xl bg-[#0B2235]/95 border border-white/10 shadow-2xl shadow-black/40 p-5 space-y-4">
                        <!-- Browser Window Chrome -->
                        <div class="flex items-center justify-between pb-3 border-b border-white/10">
                            <div class="flex items-center gap-1.5">
                                <span class="w-2.5 h-2.5 rounded-full bg-rose-400/80"></span>
                                <span class="w-2.5 h-2.5 rounded-full bg-amber-400/80"></span>
                                <span class="w-2.5 h-2.5 rounded-full bg-emerald-400/80"></span>
                            </div>
                            <span class="text-[11px] font-mono text-slate-400">Live Operations Dashboard</span>
                            <span class="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-400">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span> LIVE
                            </span>
                        </div>

                        <!-- Mini Metric Tiles -->
                        <div class="grid grid-cols-2 gap-3">
                            <div class="rounded-2xl bg-white/5 border border-white/10 p-3.5">
                                <p class="text-[11px] text-slate-400">Minutes Talked Today</p>
                                <p class="text-2xl font-extrabold text-white mt-1">184 min</p>
                                <p class="text-[11px] text-emerald-400 mt-0.5">86% calls answered</p>
                            </div>
                            <div class="rounded-2xl bg-white/5 border border-white/10 p-3.5">
                                <p class="text-[11px] text-slate-400">Needs Callback</p>
                                <p class="text-2xl font-extrabold text-[#F47F16] mt-1">3</p>
                                <p class="text-[11px] text-slate-400 mt-0.5">Auto-tracked missed</p>
                            </div>
                        </div>

                        <!-- Mini Hourly Activity Bars -->
                        <div class="rounded-2xl bg-white/5 border border-white/10 p-4">
                            <div class="flex items-center justify-between mb-3">
                                <span class="text-xs font-semibold text-white">Hourly Call Activity</span>
                                <span class="text-[11px] text-[#38BDF8] font-semibold">Peak 11:00 AM</span>
                            </div>
                            <div class="flex items-end gap-1.5 h-20">
                                <?php
                                $bars = [25, 40, 58, 95, 72, 64, 82, 55, 68, 45, 30, 18];
                                foreach ($bars as $idx => $h):
                                    $barBg = ($idx === 3) ? 'bg-[#F47F16]' : 'bg-[#29B6F6]/85';
                                ?>
                                    <div class="flex-1 rounded-t-md <?= $barBg ?>" style="height: <?= $h ?>%;"></div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Connected Phones Live Strip -->
                        <div class="space-y-2">
                            <div class="flex items-center justify-between rounded-xl bg-white/[0.04] border border-white/10 px-3.5 py-2.5 text-xs">
                                <div class="flex items-center gap-2.5">
                                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                    <span class="font-semibold text-white">Reception Desk (SIM 1 &amp; 2)</span>
                                </div>
                                <span class="text-emerald-400 font-medium">Synced just now</span>
                            </div>
                            <div class="flex items-center justify-between rounded-xl bg-white/[0.04] border border-white/10 px-3.5 py-2.5 text-xs">
                                <div class="flex items-center gap-2.5">
                                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                    <span class="font-semibold text-white">Field Sales Team (4 Phones)</span>
                                </div>
                                <span class="text-slate-300 font-medium">62 calls today</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Quantified Proof Bar (Notify Africa Style) -->
            <div class="mt-14 pt-8 border-t border-white/10 grid grid-cols-2 md:grid-cols-4 gap-6">
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-white">30 sec</p>
                    <p class="text-xs text-slate-400 mt-1">QR or 6-digit phone pairing</p>
                </div>
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-[#38BDF8]">Dual-SIM</p>
                    <p class="text-xs text-slate-400 mt-1">Track Work SIM or Both SIMs</p>
                </div>
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-[#F47F16]">Zero</p>
                    <p class="text-xs text-slate-400 mt-1">PBX hardware or desk phones</p>
                </div>
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-emerald-400">100%</p>
                    <p class="text-xs text-slate-400 mt-1">Missed call callback tracking</p>
                </div>
            </div>
        </div>

        <!-- Smooth Curved Wave Divider into Light Section -->
        <div class="absolute bottom-0 inset-x-0 overflow-hidden leading-none pointer-events-none">
            <svg viewBox="0 0 1440 72" fill="none" xmlns="http://www.w3.org/2000/svg" class="w-full h-10 sm:h-14" preserveAspectRatio="none">
                <path d="M0 32C320 82 680 -12 1080 28C1240 44 1360 52 1440 42V72H0V32Z" fill="#F6F9FC"/>
            </svg>
        </div>
    </section>

    <!-- 2. THE PROBLEM SECTION (Light Airy Section — Clear Business Pain Points) -->
    <section id="problem" class="py-20 sm:py-24 bg-[#F6F9FC] oasis-light-grid">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="max-w-2xl">
                <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#F47F16]">The Problem</span>
                <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-[#061826] mt-2">
                    Why Businesses Quietly Lose Customers Every Day on Phone Calls
                </h2>
                <p class="text-sm sm:text-base text-slate-600 mt-3 leading-relaxed">
                    Your customers call your office and sales reps on mobile numbers every single day — yet once a call happens on a regular smartphone, managers are left completely in the dark.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mt-12">
                <!-- Problem 1 -->
                <div class="rounded-3xl bg-white border border-slate-200/80 p-7 shadow-sm hover:shadow-md transition">
                    <div class="w-12 h-12 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center mb-5">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.68 13.31a16 16 0 003.41 2.6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7 2 2 0 011.72 2v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07"/><line x1="22" y1="2" x2="2" y2="22"/></svg>
                    </div>
                    <h3 class="text-lg font-extrabold text-[#061826]">Missed Calls Never Get Called Back</h3>
                    <p class="text-sm text-slate-600 mt-2.5 leading-relaxed">
                        A hot prospect calls while reception is busy or after hours. Nobody checks the missed call log, nobody follows up, and the customer calls your competitor instead.
                    </p>
                </div>

                <!-- Problem 2 -->
                <div class="rounded-3xl bg-white border border-slate-200/80 p-7 shadow-sm hover:shadow-md transition">
                    <div class="w-12 h-12 rounded-2xl bg-amber-50 text-[#F47F16] flex items-center justify-center mb-5">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
                    </div>
                    <h3 class="text-lg font-extrabold text-[#061826]">Zero Visibility Into Sales Teams</h3>
                    <p class="text-sm text-slate-600 mt-2.5 leading-relaxed">
                        You pay salaries and airtime, yet you cannot answer simple questions: <em>How many leads did we actually call today? How many minutes did each agent talk?</em>
                    </p>
                </div>

                <!-- Problem 3 -->
                <div class="rounded-3xl bg-white border border-slate-200/80 p-7 shadow-sm hover:shadow-md transition">
                    <div class="w-12 h-12 rounded-2xl bg-sky-50 text-[#0288D1] flex items-center justify-center mb-5">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
                    </div>
                    <h3 class="text-lg font-extrabold text-[#061826]">Traditional Call Centers Are Too Costly</h3>
                    <p class="text-sm text-slate-600 mt-2.5 leading-relaxed">
                        PBX boxes, IP desk phones, and VoIP contracts cost millions of shillings and tie staff to desks — even though your team already carries Android smartphones everywhere.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- 3. THE SOLUTION SECTION (Deep Marine Navy Dark Showcase — Notify Africa + CH Designs Energy) -->
    <section id="solution" class="relative py-20 sm:py-24 bg-[#061826] oasis-dot-grid text-white">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-6">
                <div class="max-w-2xl">
                    <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#38BDF8]">The Oasis Calls Solution</span>
                    <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-white mt-2">
                        Complete Call Visibility Using the <span class="text-[#38BDF8]">Phones You Already Own</span>
                    </h2>
                </div>
                <a href="<?= htmlspecialchars($playStoreUrl) ?>" target="_blank" rel="noopener"
                   class="inline-flex items-center gap-2 px-5 py-2.5 rounded-full bg-white/10 hover:bg-white/15 border border-white/15 text-xs font-bold text-white transition self-start lg:self-auto">
                    Download Android App on Google Play &nearr;
                </a>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5 mt-12">
                <?php
                $solutions = [
                    [
                        'tag' => 'REAL-TIME SYNC',
                        'title' => 'Automatic Dual-SIM Tracking',
                        'desc' => 'Install Oasis Calls on any staff Android phone. Incoming, outgoing, missed, and rejected calls sync automatically across SIM 1, SIM 2, or Both — even in the background.',
                        'accent' => 'border-l-[#38BDF8]',
                        'badge' => 'text-[#38BDF8]',
                    ],
                    [
                        'tag' => 'REVENUE RECOVERY',
                        'title' => 'Zero-Leak "Never Attended" List',
                        'desc' => 'Every unanswered caller lands in your live Missed Calls recovery queue and automatically clears the moment any team member calls them back and connects.',
                        'accent' => 'border-l-[#F47F16]',
                        'badge' => 'text-[#F47F16]',
                    ],
                    [
                        'tag' => 'TAMPER-PROOF',
                        'title' => 'QR Pairing & Staff Settings Lock',
                        'desc' => 'Connect a new phone in 30 seconds by scanning a QR code or entering a 6-digit code. Once paired, settings lock automatically so staff cannot disconnect tracking.',
                        'accent' => 'border-l-emerald-400',
                        'badge' => 'text-emerald-400',
                    ],
                    [
                        'tag' => 'EXECUTIVE INSIGHTS',
                        'title' => 'Hourly Charts & One-Click PDF Reports',
                        'desc' => 'Monitor total minutes talked, connect rates, peak call hours, and team performance for Today, Yesterday, Last 7 Days, or any Custom Date Range — export clean A4 PDFs.',
                        'accent' => 'border-l-[#38BDF8]',
                        'badge' => 'text-[#38BDF8]',
                    ],
                    [
                        'tag' => 'SALES VELOCITY',
                        'title' => 'Leads Pipeline & Auto-Dialer CRM',
                        'desc' => 'Upload CSV lead lists from the web portal and push them straight to agent phones with a 5-second Auto-Dialer, post-call notes, and instant WhatsApp/SMS follow-ups.',
                        'accent' => 'border-l-[#F47F16]',
                        'badge' => 'text-[#F47F16]',
                    ],
                    [
                        'tag' => 'DEVELOPER READY',
                        'title' => 'ERP / CRM REST API & Webhooks',
                        'desc' => 'Connect Oasis Calls straight to your existing accounting, hospital, real estate, or ERP system with live webhooks and scoped REST API keys.',
                        'accent' => 'border-l-emerald-400',
                        'badge' => 'text-emerald-400',
                    ],
                ];
                foreach ($solutions as $sol):
                ?>
                    <div class="rounded-2xl bg-[#0B2235]/85 border border-white/10 border-l-4 <?= $sol['accent'] ?> p-6 hover:bg-[#0F2B42] transition">
                        <span class="text-[10px] font-extrabold uppercase tracking-widest <?= $sol['badge'] ?>"><?= $sol['tag'] ?></span>
                        <h3 class="text-lg font-bold text-white mt-2"><?= $sol['title'] ?></h3>
                        <p class="text-sm text-slate-300 mt-2.5 leading-relaxed"><?= $sol['desc'] ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- 4. HOW IT WORKS (Light Clean 3-Step Flow + Play Store Download Callout) -->
    <section id="how-it-works" class="py-20 sm:py-24 bg-white">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="text-center max-w-2xl mx-auto">
                <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#0288D1]">Simple Setup</span>
                <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-[#061826] mt-2">
                    Go Live in Under 2 Minutes
                </h2>
                <p class="text-sm sm:text-base text-slate-600 mt-3">
                    No cables, no PBX technicians, and no complicated IT training.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 mt-14">
                <div class="rounded-3xl bg-[#F6F9FC] border border-slate-200/80 p-7">
                    <span class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#061826] text-[#38BDF8] font-extrabold text-sm">01</span>
                    <h3 class="text-lg font-extrabold text-[#061826] mt-5">Create Your Cloud Workspace</h3>
                    <p class="text-sm text-slate-600 mt-2 leading-relaxed">
                        Sign up online in 30 seconds to get your private organization dashboard, 6-digit pairing code, and scannable QR code.
                    </p>
                </div>

                <div class="rounded-3xl bg-[#F6F9FC] border border-slate-200/80 p-7">
                    <span class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#061826] text-[#F47F16] font-extrabold text-sm">02</span>
                    <h3 class="text-lg font-extrabold text-[#061826] mt-5">Install App &amp; Scan QR Code</h3>
                    <p class="text-sm text-slate-600 mt-2 leading-relaxed">
                        Download <strong>Oasis Calls</strong> from Google Play on each work Android phone, tap <strong>Scan QR / Barcode</strong> (or type the 6-digit code), and choose which SIM to track.
                    </p>
                </div>

                <div class="rounded-3xl bg-[#F6F9FC] border border-slate-200/80 p-7">
                    <span class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#061826] text-emerald-400 font-extrabold text-sm">03</span>
                    <h3 class="text-lg font-extrabold text-[#061826] mt-5">Monitor Calls &amp; Grow Sales</h3>
                    <p class="text-sm text-slate-600 mt-2 leading-relaxed">
                        Watch live synced calls, recover missed prospects immediately, and download clean PDF reports from any desktop or mobile browser.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- 5. PRICING SECTION (Dynamically Loaded from Live Subscription Plans) -->
    <section id="pricing" class="py-20 sm:py-24 bg-[#F6F9FC] border-t border-slate-200/70">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="text-center max-w-2xl mx-auto">
                <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#F47F16]">Transparent Pricing</span>
                <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-[#061826] mt-2">
                    Simple Plans Built for Growing Teams
                </h2>
                <p class="text-sm sm:text-base text-slate-600 mt-3">
                    Pay in TZS, KES, or USD. Upgrade anytime as you add more sales and reception phones.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mt-12">
                <?php foreach (['starter', 'growth', 'enterprise'] as $pKey):
                    $p = $plans[$pKey] ?? null;
                    if (!$p) continue;
                    $isFeatured = ($pKey === 'growth');
                ?>
                    <div class="rounded-3xl p-7 flex flex-col justify-between transition <?= $isFeatured
                        ? 'bg-[#061826] text-white border-2 border-[#29B6F6] shadow-2xl shadow-sky-900/20'
                        : 'bg-white text-[#061826] border border-slate-200/90 shadow-sm' ?>">
                        <div>
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="text-xl font-extrabold"><?= htmlspecialchars((string) $p['name']) ?></h3>
                                <?php if (!empty($p['badge'])): ?>
                                    <span class="px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase <?= $isFeatured ? 'bg-[#29B6F6] text-[#061826]' : 'bg-sky-100 text-[#0288D1]' ?>">
                                        <?= htmlspecialchars((string) $p['badge']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <p class="text-xs mt-1.5 <?= $isFeatured ? 'text-slate-300' : 'text-slate-500' ?>"><?= htmlspecialchars((string) $p['tagline']) ?></p>

                            <div class="mt-6 pb-6 border-b <?= $isFeatured ? 'border-white/10' : 'border-slate-100' ?>">
                                <span class="text-3xl font-extrabold tracking-tight">TZS <?= number_format((float) $p['monthly_tzs']) ?></span>
                                <span class="text-xs <?= $isFeatured ? 'text-slate-400' : 'text-slate-500' ?>"> / month</span>
                                <p class="text-[11px] mt-1 <?= $isFeatured ? 'text-slate-400' : 'text-slate-500' ?>">
                                    or $<?= number_format((float) $p['monthly_usd']) ?>/mo • KES <?= number_format((float) $p['monthly_kes']) ?>/mo
                                </p>
                            </div>

                            <ul class="mt-6 space-y-2.5 text-sm">
                                <li class="flex items-center gap-2.5">
                                    <span class="text-emerald-400 font-bold">&#10003;</span>
                                    <span>Up to <strong><?= (int) $p['max_agents'] ?></strong> connected Android phones</span>
                                </li>
                                <li class="flex items-center gap-2.5">
                                    <span class="text-emerald-400 font-bold">&#10003;</span>
                                    <span><strong><?= (int) $p['retention_days'] ?> days</strong> cloud history &amp; PDF reports</span>
                                </li>
                                <li class="flex items-center gap-2.5">
                                    <span class="text-emerald-400 font-bold">&#10003;</span>
                                    <span>QR / 6-digit pairing &amp; Staff Settings Lock</span>
                                </li>
                                <li class="flex items-center gap-2.5">
                                    <span class="text-emerald-400 font-bold">&#10003;</span>
                                    <span>Up to <strong><?= (int) $p['max_api_keys'] ?></strong> ERP / CRM API key<?= (int) $p['max_api_keys'] === 1 ? '' : 's' ?></span>
                                </li>
                            </ul>
                        </div>

                        <a href="<?= $isLoggedIn ? htmlspecialchars($dashboardHref) : '/register' ?>"
                           class="mt-8 block text-center py-3 rounded-full text-sm font-extrabold transition <?= $isFeatured
                               ? 'bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826]'
                               : 'bg-[#061826] hover:bg-slate-800 text-white' ?>">
                            Get Started with <?= htmlspecialchars((string) $p['name']) ?>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- 6. FINAL CTA BANNER + CURVED-TOP FOOTER (CH Designs + Notify Africa Signature Finish) -->
    <div class="relative bg-[#061826] text-white overflow-hidden">
        <!-- Curved Top Wave -->
        <div class="w-full overflow-hidden leading-none bg-[#F6F9FC]">
            <svg viewBox="0 0 1440 68" fill="none" xmlns="http://www.w3.org/2000/svg" class="w-full h-10 sm:h-14" preserveAspectRatio="none">
                <path d="M0 44C380 -16 960 72 1440 16V68H0V44Z" fill="#061826"/>
            </svg>
        </div>

        <!-- CTA Banner -->
        <section class="max-w-5xl mx-auto px-5 sm:px-6 pt-14 pb-16 text-center">
            <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight">
                Ready to See Every Business Call Clearly?
            </h2>
            <p class="text-sm sm:text-base text-slate-300 mt-3 max-w-xl mx-auto">
                Create your workspace today, download Oasis Calls on Google Play, and pair your first team phone in 30 seconds.
            </p>
            <div class="flex flex-wrap items-center justify-center gap-4 mt-8">
                <a href="<?= $isLoggedIn ? htmlspecialchars($dashboardHref) : '/register' ?>"
                   class="px-8 py-3.5 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-sm font-extrabold shadow-lg shadow-sky-500/20 transition">
                    <?= $isLoggedIn ? 'Open Your Dashboard' : 'Create Free Account' ?>
                </a>
                <a href="<?= htmlspecialchars($playStoreUrl) ?>" target="_blank" rel="noopener"
                   class="inline-flex items-center gap-3 px-6 py-2.5 rounded-full bg-black/75 hover:bg-black border border-white/25 hover:border-[#38BDF8]/60 text-white transition">
                    <svg class="w-5 h-5 shrink-0" viewBox="0 0 512 512" aria-hidden="true">
                        <path fill="#00D2FF" d="M32.5 28.4C26.7 34.5 23.3 44 23.3 56.3v399.4c0 12.3 3.4 21.8 9.2 27.9l1.5 1.4 223.7-223.7v-5.3L34 27l-1.5 1.4z"/>
                        <path fill="#00F076" d="M332.3 336l-74.6-74.7v-5.3l74.6-74.7 1.7 1 88.4 50.2c25.2 14.3 25.2 37.8 0 52.1l-88.4 50.2-1.7 1.2z"/>
                        <path fill="#FF3A44" d="M334 334.8L257.7 258.6 32.5 483.8c8.3 8.8 22 9.9 37.6 1.1L334 334.8z"/>
                        <path fill="#FFC900" d="M334 182.3L70.1 32.2C54.5 23.4 40.8 24.5 32.5 33.3l225.2 225.3L334 182.3z"/>
                    </svg>
                    <span class="text-left leading-tight">
                        <span class="block text-[9px] uppercase tracking-wider text-slate-300 font-semibold">Download on</span>
                        <span class="block text-sm font-bold text-white">Google Play</span>
                    </span>
                </a>
            </div>
        </section>

        <!-- 4-Column Footer -->
        <footer class="max-w-6xl mx-auto px-5 sm:px-6 pt-12 pb-8 border-t border-white/10">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-8 text-sm">
                <div class="space-y-3">
                    <div class="flex items-center gap-2.5">
                        <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-8 h-8 rounded-lg">
                        <span class="text-base font-extrabold text-white">Oasis <span class="text-[#38BDF8]">Calls</span></span>
                    </div>
                    <p class="text-xs text-slate-400 leading-relaxed">
                        Call intelligence, Dual-SIM Android sync, missed call recovery, and CRM auto-dialing built by Oasis Technologies for businesses across East Africa.
                    </p>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold uppercase tracking-wider text-slate-300 mb-3">Platform</h4>
                    <ul class="space-y-2 text-xs text-slate-400">
                        <li><a href="#problem" class="hover:text-white transition">The Problem</a></li>
                        <li><a href="#solution" class="hover:text-white transition">Our Solution</a></li>
                        <li><a href="#how-it-works" class="hover:text-white transition">How It Works</a></li>
                        <li><a href="#pricing" class="hover:text-white transition">Pricing</a></li>
                    </ul>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold uppercase tracking-wider text-slate-300 mb-3">Access &amp; App</h4>
                    <ul class="space-y-2 text-xs text-slate-400">
                        <li><a href="/login" class="hover:text-white transition">Portal Sign In</a></li>
                        <li><a href="/register" class="hover:text-white transition">Create Workspace</a></li>
                        <li><a href="<?= htmlspecialchars($playStoreUrl) ?>" target="_blank" rel="noopener" class="hover:text-[#38BDF8] transition">Google Play Store</a></li>
                    </ul>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold uppercase tracking-wider text-slate-300 mb-3">Legal &amp; Contact</h4>
                    <ul class="space-y-2 text-xs text-slate-400">
                        <li><a href="/privacy-policy" class="hover:text-white transition">Privacy Policy</a></li>
                        <li><a href="/delete-account" class="hover:text-white transition">Delete Account &amp; Data</a></li>
                        <li class="pt-1 text-slate-300">Oasis Technologies • Dar es Salaam, Tanzania</li>
                    </ul>
                </div>
            </div>

            <div class="mt-10 pt-6 border-t border-white/10 flex flex-wrap items-center justify-between gap-3 text-xs text-slate-500">
                <span>&copy; <?= date('Y') ?> Oasis Technologies. All rights reserved.</span>
                <span>Secure Multi-Tenant Cloud Platform</span>
            </div>

            <!-- Signature Oversized Outlined Wordmark (CH Designs Touch) -->
            <div class="mt-6 text-center select-none overflow-hidden" aria-hidden="true">
                <span class="block text-5xl sm:text-7xl lg:text-8xl font-extrabold tracking-[0.14em] oasis-wordmark-outline leading-none">
                    OASIS CALLS
                </span>
            </div>
        </footer>
    </div>

    <script>
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('/sw.js').catch(() => {});
        }
    </script>
</body>
</html>
    <?php
    exit;
}
