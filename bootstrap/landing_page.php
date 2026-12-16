<?php

declare(strict_types=1);

use CallsCloudStandalone\PortalEngine;

/**
 * Render the public Oasis Calls Agent-as-a-Service (Hybrid Human + AI Managed Call Operations) landing page.
 * Positions Oasis Technologies as a done-for-you Call Operations & Missed-Call Recovery Agency
 * backed by AI automation, Android Dual-SIM syncing, and dynamic retainer packages.
 */
function renderOasisLandingPage(PortalEngine $engine, ?array $currentUser = null): void
{
    $plans = $engine->getActiveSubscriptionPlans();
    $isLoggedIn = is_array($currentUser);
    $dashboardHref = $isLoggedIn
        ? (oasisIsSuperAdmin($currentUser) ? '/?tab=sa_overview' : '/?tab=summary')
        : '/login';
    $playStoreUrl = 'https://play.google.com/store/apps/details?id=tz.co.oasistech.callsanalyzer';
    $whatsappNumber = '255659699101';
    $whatsappHireUrl = 'https://wa.me/' . $whatsappNumber . '?text=' . rawurlencode('Habari Oasis Technologies! Ningependa ku-hire Call Operations Agent (Hybrid Human + AI) na kuanza Free 7-Day Managed Call Audit kwa biashara yangu.');
    $whatsappDemoUrl = 'https://wa.me/' . $whatsappNumber . '?text=' . rawurlencode('Habari! Ningependa maelezo ya Managed Call Operations Agent na Free 7-Day Missed-Call Audit ya Oasis Calls.');
    ?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Oasis Calls — Hire Your Hybrid AI + Human Call Operations Agent | Oasis Technologies</title>
    <meta name="description" content="Stop managing dashboards. Hire Oasis Technologies' Hybrid Human + AI Call Operations Agents to monitor your office SIM phones, recover missed calls on WhatsApp/SMS, audit recordings, and send daily executive reports.">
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
    <link rel="stylesheet" href="https://vdk-viber-runtime-prod.bot.botpress.host/edge/webchat.css" />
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

    <!-- Floating Glass-Pill Sticky Navigation -->
    <header class="fixed top-0 inset-x-0 z-50 px-4 sm:px-6 pt-4">
        <div class="max-w-6xl mx-auto rounded-full bg-[#061826]/85 backdrop-blur-xl border border-white/10 shadow-xl shadow-black/20 px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
            <a href="/" class="flex items-center gap-2.5 shrink-0">
                <img src="/favicon.svg?v=4" alt="Oasis Calls" class="w-9 h-9 rounded-xl shadow-sm">
                <div class="leading-tight">
                    <span class="block text-sm font-extrabold tracking-tight text-white">Oasis <span class="text-[#38BDF8]">Calls</span></span>
                    <span class="hidden sm:block text-[10px] font-medium text-slate-400">Managed Call Operations • Oasis Technologies</span>
                </div>
            </a>

            <nav class="hidden md:flex items-center gap-7 text-xs font-semibold text-slate-300">
                <a href="#problem" class="hover:text-white transition">The Problem</a>
                <a href="#solution" class="hover:text-white transition">Your Agent</a>
                <a href="#how-it-works" class="hover:text-white transition">How It Works</a>
                <a href="#pricing" class="hover:text-white transition">Agent Packages</a>
                <a href="/brochure" class="text-[#38BDF8] hover:text-sky-300 transition">Brochure</a>
            </nav>

            <!-- Grouped Right Pill CTA -->
            <div class="flex items-center gap-1.5 rounded-full bg-white/5 border border-white/10 p-1">
                <?php if ($isLoggedIn): ?>
                    <a href="<?= htmlspecialchars($dashboardHref) ?>"
                       class="px-4 py-2 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-xs font-extrabold transition">
                        Open Portal &rarr;
                    </a>
                <?php else: ?>
                    <a href="/login"
                       class="px-3.5 py-2 rounded-full text-xs font-semibold text-slate-200 hover:text-white transition">
                        Client Portal
                    </a>
                    <a href="#pricing"
                       class="px-4 py-2 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-xs font-extrabold shadow-sm transition">
                        Hire an Agent
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- 1. HERO SECTION (Hybrid Human + AI Managed Agency Positioning) -->
    <section class="relative oasis-hero-glow oasis-dot-grid text-white pt-32 sm:pt-36 pb-20 sm:pb-28 overflow-hidden">
        <div class="max-w-6xl mx-auto px-5 sm:px-6 relative z-10">
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-12 items-center">
                <!-- Left Copy -->
                <div class="lg:col-span-7 space-y-6">
                    <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-white/5 border border-[#38BDF8]/30 text-[11px] font-bold tracking-wider uppercase text-[#38BDF8]">
                        <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                        Hybrid Human + AI Agent as a Service • Done For You
                    </div>

                    <h1 class="text-4xl sm:text-5xl lg:text-[54px] font-extrabold tracking-tight leading-[1.08] text-white">
                        Hire a Call Operations Agent That <span class="text-[#38BDF8]">Recovers Every Missed Customer</span>.
                    </h1>

                    <p class="text-base sm:text-lg text-slate-300 leading-relaxed max-w-xl">
                        Busy business owners don't want another software dashboard to manage. Pair your existing office Android phones in 2 minutes, and <strong class="text-white font-semibold">Oasis Technologies' Hybrid AI + Human Agents</strong> monitor every call, follow up missed leads on WhatsApp &amp; SMS, audit recordings, and deliver daily executive reports for you.
                    </p>

                    <!-- Primary Action Row: Hire Your Agent (Free 7-Day Audit) + Online Enrollment + Google Play -->
                    <div class="flex flex-wrap items-center gap-3.5 pt-2">
                        <a href="<?= htmlspecialchars($whatsappHireUrl) ?>" target="_blank" rel="noopener"
                           class="inline-flex items-center gap-2 px-6 py-3.5 rounded-full bg-[#25D366] hover:bg-[#20BD5A] text-[#061826] text-sm font-extrabold shadow-lg shadow-emerald-500/25 transition">
                            <svg class="w-4 h-4 shrink-0" viewBox="0 0 32 32" fill="currentColor" aria-hidden="true"><path d="M16.004 3.2C8.94 3.2 3.2 8.938 3.2 16c0 2.256.59 4.46 1.712 6.4L3.2 28.8l6.584-1.724A12.74 12.74 0 0016.004 28.8C23.066 28.8 28.8 23.062 28.8 16S23.066 3.2 16.004 3.2zm0 23.434a10.6 10.6 0 01-5.408-1.482l-.388-.23-3.908 1.024 1.044-3.81-.252-.4A10.58 10.58 0 015.37 16c0-5.864 4.77-10.634 10.634-10.634S26.638 10.136 26.638 16 21.868 26.634 16.004 26.634zm5.83-7.962c-.32-.16-1.89-.932-2.182-1.038-.294-.106-.508-.16-.722.16-.214.32-.826 1.038-1.014 1.252-.186.214-.374.24-.694.08-.32-.16-1.35-.498-2.572-1.586-.95-.848-1.592-1.894-1.778-2.214-.188-.32-.02-.494.14-.652.144-.144.32-.374.48-.56.16-.186.214-.32.32-.534.106-.214.054-.4-.026-.56-.08-.16-.722-1.738-.988-2.378-.26-.624-.524-.54-.722-.55h-.614c-.214 0-.56.08-.854.4-.294.32-1.12 1.094-1.12 2.668s1.148 3.094 1.308 3.308c.16.214 2.256 3.446 5.466 4.832.764.33 1.36.526 1.824.674.766.244 1.464.21 2.016.126.614-.092 1.89-.772 2.156-1.518.268-.748.268-1.388.188-1.52-.08-.134-.294-.214-.614-.374z"/></svg>
                            <span>Hire Your Agent (Free 7-Day Audit)</span>
                        </a>

                        <a href="<?= $isLoggedIn ? htmlspecialchars($dashboardHref) : '/register' ?>"
                           class="inline-flex items-center gap-2 px-6 py-3.5 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-sm font-extrabold shadow-lg shadow-sky-500/20 transition">
                            <span><?= $isLoggedIn ? 'Open Client Portal' : 'Enroll Business Online' ?></span>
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
                                <span class="block text-[9px] uppercase tracking-wider text-slate-300 font-semibold">Companion App</span>
                                <span class="block text-sm font-bold text-white group-hover:text-[#38BDF8] transition">Google Play</span>
                            </span>
                        </a>
                    </div>

                    <p class="text-xs text-slate-400">
                        Zero dashboards to learn • Works on your existing Vodacom, Airtel, Yas, Halotel &amp; Safaricom Android SIMs • Managed daily by Oasis Technologies.
                    </p>
                </div>

                <!-- Right Live Managed Agency Desk Preview Card -->
                <div class="lg:col-span-5">
                    <div class="rounded-3xl bg-[#0B2235]/95 border border-white/10 shadow-2xl shadow-black/40 p-5 space-y-4">
                        <!-- Operator Console Header -->
                        <div class="flex items-center justify-between pb-3 border-b border-white/10">
                            <div class="flex items-center gap-1.5">
                                <span class="w-2.5 h-2.5 rounded-full bg-rose-400/80"></span>
                                <span class="w-2.5 h-2.5 rounded-full bg-amber-400/80"></span>
                                <span class="w-2.5 h-2.5 rounded-full bg-emerald-400/80"></span>
                            </div>
                            <span class="text-[11px] font-mono text-slate-300">OasisTech Managed Desk</span>
                            <span class="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-400">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span> AGENT ON DUTY
                            </span>
                        </div>

                        <!-- Outcome Metric Tiles -->
                        <div class="grid grid-cols-2 gap-3">
                            <div class="rounded-2xl bg-white/5 border border-white/10 p-3.5">
                                <p class="text-[11px] text-slate-400">Missed Leads Recovered</p>
                                <p class="text-2xl font-extrabold text-emerald-400 mt-1">14 / 16</p>
                                <p class="text-[11px] text-slate-300 mt-0.5">88% via WhatsApp &amp; SMS</p>
                            </div>
                            <div class="rounded-2xl bg-white/5 border border-white/10 p-3.5">
                                <p class="text-[11px] text-slate-400">Staff Target Score</p>
                                <p class="text-2xl font-extrabold text-[#F47F16] mt-1">108%</p>
                                <p class="text-[11px] text-slate-300 mt-0.5">Audited by OasisTech</p>
                            </div>
                        </div>

                        <!-- Mini Hourly Activity Bars -->
                        <div class="rounded-2xl bg-white/5 border border-white/10 p-4">
                            <div class="flex items-center justify-between mb-3">
                                <span class="text-xs font-semibold text-white">Monitored Call &amp; Recovery Pulse</span>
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

                        <!-- Live Agent Actions Feed -->
                        <div class="space-y-2">
                            <div class="flex items-center justify-between rounded-xl bg-emerald-500/10 border border-emerald-400/25 px-3.5 py-2.5 text-xs">
                                <div class="flex items-center gap-2.5">
                                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                    <span class="font-semibold text-white">AI + Human Recovery Active</span>
                                </div>
                                <span class="text-emerald-300 font-semibold">4 callbacks booked</span>
                            </div>
                            <div class="flex items-center justify-between rounded-xl bg-white/[0.04] border border-white/10 px-3.5 py-2.5 text-xs">
                                <div class="flex items-center gap-2.5">
                                    <span class="w-2 h-2 rounded-full bg-[#38BDF8]"></span>
                                    <span class="font-semibold text-white">Daily Boss Report Ready</span>
                                </div>
                                <span class="text-slate-300 font-medium">62 calls • 184 min</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Quantified Outcome Proof Bar -->
            <div class="mt-14 pt-8 border-t border-white/10 grid grid-cols-2 md:grid-cols-4 gap-6">
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-white">Human + AI</p>
                    <p class="text-xs text-slate-400 mt-1">Managed OasisTech operations desk</p>
                </div>
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-[#38BDF8]">&lt; 2 min</p>
                    <p class="text-xs text-slate-400 mt-1">Automated missed-call WA/SMS recovery</p>
                </div>
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-[#F47F16]">Zero</p>
                    <p class="text-xs text-slate-400 mt-1">PBX hardware or DIY dashboard stress</p>
                </div>
                <div>
                    <p class="text-2xl sm:text-3xl font-extrabold text-emerald-400">100%</p>
                    <p class="text-xs text-slate-400 mt-1">Permanent 2AM call &amp; audio archive</p>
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

    <!-- 2. THE PROBLEM SECTION -->
    <section id="problem" class="py-20 sm:py-24 bg-[#F6F9FC] oasis-light-grid">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="max-w-2xl">
                <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#F47F16]">Why DIY Software Isn't Enough</span>
                <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-[#061826] mt-2">
                    Why Businesses Still Lose Customers Even When They Buy Software
                </h2>
                <p class="text-sm sm:text-base text-slate-600 mt-3 leading-relaxed">
                    Software tools sit unused when business owners are busy closing deals. What you actually need is a reliable operations agent that watches every call and acts on your behalf every single day.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mt-12">
                <!-- Problem 1 -->
                <div class="rounded-3xl bg-white border border-slate-200/80 p-7 shadow-sm hover:shadow-md transition">
                    <div class="w-12 h-12 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center mb-5">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.68 13.31a16 16 0 003.41 2.6l1.27-1.27a2 2 0 012.11-.45 12.84 12.84 0 002.81.7 2 2 0 011.72 2v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07"/><line x1="22" y1="2" x2="2" y2="22"/></svg>
                    </div>
                    <h3 class="text-lg font-extrabold text-[#061826]">Missed Buyers Call Competitors</h3>
                    <p class="text-sm text-slate-600 mt-2.5 leading-relaxed">
                        A hot customer calls while reception is busy or after hours. Nobody checks the missed call list, nobody texts them back, and that revenue disappears silently.
                    </p>
                </div>

                <!-- Problem 2 -->
                <div class="rounded-3xl bg-white border border-slate-200/80 p-7 shadow-sm hover:shadow-md transition">
                    <div class="w-12 h-12 rounded-2xl bg-amber-50 text-[#F47F16] flex items-center justify-center mb-5">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    </div>
                    <h3 class="text-lg font-extrabold text-[#061826]">No Time to Babysit Dashboards</h3>
                    <p class="text-sm text-slate-600 mt-2.5 leading-relaxed">
                        As a director or manager, you don't have two hours every evening to audit staff call logs, check call recordings, and calculate daily sales target percentages yourself.
                    </p>
                </div>

                <!-- Problem 3 -->
                <div class="rounded-3xl bg-white border border-slate-200/80 p-7 shadow-sm hover:shadow-md transition">
                    <div class="w-12 h-12 rounded-2xl bg-sky-50 text-[#0288D1] flex items-center justify-center mb-5">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    </div>
                    <h3 class="text-lg font-extrabold text-[#061826]">Deleted Call Logs &amp; Blind Spots</h3>
                    <p class="text-sm text-slate-600 mt-2.5 leading-relaxed">
                        Staff clear phone call histories or leave with the company SIM, wiping your customer numbers — while traditional PBX call centers cost millions in hardware.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- 3. THE SOLUTION SECTION — HYBRID HUMAN + AI AGENT DELIVERABLES -->
    <section id="solution" class="relative py-20 sm:py-24 bg-[#061826] oasis-dot-grid text-white">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-6">
                <div class="max-w-2xl">
                    <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#38BDF8]">Your Hybrid Human + AI Call Agent</span>
                    <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-white mt-2">
                        What Oasis Technologies <span class="text-[#38BDF8]">Executes For You</span> Every Day
                    </h2>
                </div>
                <a href="/brochure"
                   class="inline-flex items-center gap-2 px-5 py-2.5 rounded-full bg-white/10 hover:bg-white/15 border border-white/15 text-xs font-bold text-white transition self-start lg:self-auto">
                    View 1-Page Executive Brochure (PDF) &nearr;
                </a>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5 mt-12">
                <?php
                $solutions = [
                    [
                        'tag' => '24/7 AI RECOVERY',
                        'title' => 'Instant Missed-Call Follow-Up',
                        'desc' => 'The moment a customer call goes unanswered on any staff SIM, our automated agent reaches out via branded BulkSMS or WhatsApp so the buyer stays engaged until your team calls back.',
                        'accent' => 'border-l-[#F47F16]',
                        'badge' => 'text-[#F47F16]',
                    ],
                    [
                        'tag' => 'HUMAN CALL AUDITORS',
                        'title' => 'Managed Quality & Recording Audits',
                        'desc' => 'Our OasisTech account specialists review your team\'s missed-call queues, talk times, and archived call recordings to spot lost deals, slow callbacks, and coaching gaps.',
                        'accent' => 'border-l-[#38BDF8]',
                        'badge' => 'text-[#38BDF8]',
                    ],
                    [
                        'tag' => 'ZERO DASHBOARD WORK',
                        'title' => 'Daily Executive Boss Briefings',
                        'desc' => 'Receive clean daily & weekly summaries of total calls, recovered prospects, top callers, and Target vs Actual % — plus full portal login access anytime you want to drill in.',
                        'accent' => 'border-l-emerald-400',
                        'badge' => 'text-emerald-400',
                    ],
                    [
                        'tag' => 'TAMPER-PROOF ARCHIVE',
                        'title' => 'Nightly 2:00 AM Permanent Backup',
                        'desc' => 'Every call log and matched call recording is archived permanently in the cloud. Even if a staff member deletes their phone log, your business keeps the complete record.',
                        'accent' => 'border-l-[#38BDF8]',
                        'badge' => 'text-[#38BDF8]',
                    ],
                    [
                        'tag' => 'STAFF ACCOUNTABILITY',
                        'title' => 'Target Enforcement & Settings Lock',
                        'desc' => 'We configure daily, weekly, and monthly call & talk-time targets per phone and lock staff app settings so tracking stays active across SIM 1, SIM 2, or Both.',
                        'accent' => 'border-l-[#F47F16]',
                        'badge' => 'text-[#F47F16]',
                    ],
                    [
                        'tag' => 'AFTER-HOURS PROTECTION',
                        'title' => 'Auto Call Redirect & ERP Webhooks',
                        'desc' => 'Automatically route after-hours or weekend calls to on-duty managers and push live call events straight into your hospital, real estate, accounting, or ERP system.',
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

    <!-- 4. HOW IT WORKS (Done-For-You 3-Step Managed Onboarding) -->
    <section id="how-it-works" class="py-20 sm:py-24 bg-white">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="text-center max-w-2xl mx-auto">
                <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#0288D1]">Done-For-You Onboarding</span>
                <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-[#061826] mt-2">
                    Your Managed Call Agent Goes Live in 3 Steps
                </h2>
                <p class="text-sm sm:text-base text-slate-600 mt-3">
                    No cables, no PBX technicians, and zero staff IT training required.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8 mt-14">
                <div class="rounded-3xl bg-[#F6F9FC] border border-slate-200/80 p-7">
                    <span class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#061826] text-[#38BDF8] font-extrabold text-sm">01</span>
                    <h3 class="text-lg font-extrabold text-[#061826] mt-5">Start Your Free 7-Day Managed Audit</h3>
                    <p class="text-sm text-slate-600 mt-2 leading-relaxed">
                        Message Oasis Technologies on WhatsApp or enroll online. We provision your private client workspace, configure your missed-call follow-ups, and assign your Operations Agent.
                    </p>
                </div>

                <div class="rounded-3xl bg-[#F6F9FC] border border-slate-200/80 p-7">
                    <span class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#061826] text-[#F47F16] font-extrabold text-sm">02</span>
                    <h3 class="text-lg font-extrabold text-[#061826] mt-5">Connect Your Office Phones (2 Min)</h3>
                    <p class="text-sm text-slate-600 mt-2 leading-relaxed">
                        Install the <strong>Oasis Calls</strong> companion app on your staff Android phones and scan our QR code. Settings lock automatically — keeping your existing SIM numbers untouched.
                    </p>
                </div>

                <div class="rounded-3xl bg-[#F6F9FC] border border-slate-200/80 p-7">
                    <span class="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-[#061826] text-emerald-400 font-extrabold text-sm">03</span>
                    <h3 class="text-lg font-extrabold text-[#061826] mt-5">Receive Recovered Leads &amp; Reports</h3>
                    <p class="text-sm text-slate-600 mt-2 leading-relaxed">
                        Our Hybrid AI + Human desk tracks every call, recovers missed customers via WhatsApp/SMS, audits recordings, and delivers crisp executive reports straight to you.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- 5. "HIRE AN AGENT" OUTCOME-BASED RETAINER PACKAGES (Dynamically Loaded from Live Plans) -->
    <section id="pricing" class="py-20 sm:py-24 bg-[#F6F9FC] border-t border-slate-200/70">
        <div class="max-w-6xl mx-auto px-5 sm:px-6">
            <div class="text-center max-w-2xl mx-auto">
                <span class="inline-block text-xs font-extrabold uppercase tracking-widest text-[#F47F16]">Hire Your Call Operations Agent</span>
                <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight text-[#061826] mt-2">
                    Outcome-Based Monthly Retainers
                </h2>
                <p class="text-sm sm:text-base text-slate-600 mt-3">
                    Less than the cost of hiring one junior receptionist — with 24/7 AI recovery, human call auditing, and zero sick days. Pay in TZS, KES, or USD.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mt-12">
                <?php foreach (['starter', 'growth', 'enterprise'] as $pKey):
                    $p = $plans[$pKey] ?? null;
                    if (!$p) continue;
                    $isFeatured = ($pKey === 'growth');
                    $planWaUrl = 'https://wa.me/' . $whatsappNumber . '?text=' . rawurlencode(
                        'Habari Oasis Technologies! Ningependa ku-hire package ya "' . $p['name'] . '" (TZS ' . number_format((float) $p['monthly_tzs']) . '/mwezi) na kuanza Free 7-Day Managed Call Audit.'
                    );
                    $featuresList = is_array($p['features'] ?? null) && !empty($p['features'])
                        ? $p['features']
                        : [
                            'Up to ' . (int) $p['max_agents'] . ' monitored Android business phones',
                            (int) $p['retention_days'] . '-day permanent cloud call & audio archive',
                            'Automated missed-call WhatsApp & BulkSMS recovery',
                            'Dedicated OasisTech human auditing & executive reports',
                        ];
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
                                <span class="text-xs <?= $isFeatured ? 'text-slate-400' : 'text-slate-500' ?>"> / month retainer</span>
                                <p class="text-[11px] mt-1 <?= $isFeatured ? 'text-slate-400' : 'text-slate-500' ?>">
                                    or $<?= number_format((float) $p['monthly_usd']) ?>/mo • KES <?= number_format((float) $p['monthly_kes']) ?>/mo • Up to <?= (int) $p['max_agents'] >= 999 ? 'Unlimited' : (int) $p['max_agents'] ?> phones
                                </p>
                            </div>

                            <ul class="mt-6 space-y-2.5 text-sm">
                                <?php foreach ($featuresList as $feat): ?>
                                    <li class="flex items-start gap-2.5">
                                        <span class="text-emerald-400 font-bold mt-0.5">&#10003;</span>
                                        <span><?= htmlspecialchars((string) $feat) ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>

                        <div class="mt-8 space-y-2.5">
                            <a href="<?= htmlspecialchars($planWaUrl) ?>" target="_blank" rel="noopener"
                               class="block text-center py-3 rounded-full text-sm font-extrabold transition <?= $isFeatured
                                   ? 'bg-[#25D366] hover:bg-[#20BD5A] text-[#061826]'
                                   : 'bg-[#061826] hover:bg-slate-800 text-white' ?>">
                                Hire <?= htmlspecialchars((string) $p['name']) ?> &rarr;
                            </a>
                            <a href="<?= $isLoggedIn ? htmlspecialchars($dashboardHref) : '/register' ?>"
                               class="block text-center text-xs font-bold <?= $isFeatured ? 'text-[#38BDF8] hover:text-sky-300' : 'text-[#0288D1] hover:underline' ?>">
                                Or enroll online for Free 7-Day Audit
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- 6. FINAL CTA BANNER + CURVED-TOP FOOTER -->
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
                Let Us Audit Your Office Calls Free for 7 Days.
            </h2>
            <p class="text-sm sm:text-base text-slate-300 mt-3 max-w-xl mx-auto">
                See exactly how many customers your business is missing every week — and watch our Hybrid AI + Human Agents recover them before you pay a single shilling.
            </p>
            <div class="flex flex-wrap items-center justify-center gap-4 mt-8">
                <a href="<?= htmlspecialchars($whatsappHireUrl) ?>" target="_blank" rel="noopener"
                   class="inline-flex items-center gap-2 px-7 py-3.5 rounded-full bg-[#25D366] hover:bg-[#20BD5A] text-[#061826] text-sm font-extrabold shadow-lg shadow-emerald-500/20 transition">
                    <span>Start Free 7-Day Audit on WhatsApp</span>
                </a>
                <a href="<?= $isLoggedIn ? htmlspecialchars($dashboardHref) : '/register' ?>"
                   class="px-7 py-3.5 rounded-full bg-[#29B6F6] hover:bg-[#38BDF8] text-[#061826] text-sm font-extrabold shadow-lg shadow-sky-500/20 transition">
                    <?= $isLoggedIn ? 'Open Client Portal' : 'Enroll Business Online' ?>
                </a>
                <a href="/brochure"
                   class="px-6 py-3.5 rounded-full bg-white/10 hover:bg-white/15 border border-white/20 text-white text-sm font-bold transition">
                    Download 1-Page Brochure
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
                        Hybrid Human + AI Call Operations, Missed-Call Recovery &amp; Call Quality Auditing delivered as a managed service by Oasis Technologies across East Africa.
                    </p>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold uppercase tracking-wider text-slate-300 mb-3">Managed Service</h4>
                    <ul class="space-y-2 text-xs text-slate-400">
                        <li><a href="#problem" class="hover:text-white transition">The Problem</a></li>
                        <li><a href="#solution" class="hover:text-white transition">Your Call Agent</a></li>
                        <li><a href="#how-it-works" class="hover:text-white transition">3-Step Onboarding</a></li>
                        <li><a href="#pricing" class="hover:text-white transition">Agent Retainer Packages</a></li>
                    </ul>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold uppercase tracking-wider text-slate-300 mb-3">Client Access</h4>
                    <ul class="space-y-2 text-xs text-slate-400">
                        <li><a href="/login" class="hover:text-white transition">Client &amp; Operator Portal</a></li>
                        <li><a href="/register" class="hover:text-white transition">Enroll Organization</a></li>
                        <li><a href="<?= htmlspecialchars($playStoreUrl) ?>" target="_blank" rel="noopener" class="hover:text-[#38BDF8] transition">Android Companion App</a></li>
                    </ul>
                </div>

                <div>
                    <h4 class="text-xs font-extrabold uppercase tracking-wider text-slate-300 mb-3">Legal &amp; Contact</h4>
                    <ul class="space-y-2 text-xs text-slate-400">
                        <li><a href="/privacy-policy" class="hover:text-white transition">Privacy Policy</a></li>
                        <li><a href="/delete-account" class="hover:text-white transition">Delete Account &amp; Data</a></li>
                        <li><a href="/brochure" class="hover:text-[#38BDF8] transition">1-Page Agency Brochure (PDF)</a></li>
                        <li><a href="<?= htmlspecialchars($whatsappDemoUrl) ?>" target="_blank" rel="noopener" class="text-[#25D366] hover:underline font-semibold">WhatsApp: +255 659 699 101</a></li>
                        <li class="pt-1 text-slate-300">Oasis Technologies • Dar es Salaam, Tanzania</li>
                    </ul>
                </div>
            </div>

            <div class="mt-10 pt-6 border-t border-white/10 flex flex-wrap items-center justify-between gap-3 text-xs text-slate-500">
                <span>&copy; <?= date('Y') ?> Oasis Technologies. All rights reserved.</span>
                <span>Hybrid Human + AI Call Operations Agency</span>
            </div>

            <!-- Signature Oversized Outlined Wordmark -->
            <div class="mt-6 text-center select-none overflow-hidden" aria-hidden="true">
                <span class="block text-5xl sm:text-7xl lg:text-8xl font-extrabold tracking-[0.14em] oasis-wordmark-outline leading-none">
                    OASIS CALLS
                </span>
            </div>
        </footer>
    </div>

    <!-- Floating WhatsApp Agent Booking Button (Bottom-Left) -->
    <a href="<?= htmlspecialchars($whatsappHireUrl) ?>" target="_blank" rel="noopener"
       aria-label="Chat on WhatsApp to hire your Oasis Calls agent"
       class="fixed bottom-5 left-5 z-40 inline-flex items-center gap-2.5 pl-3.5 pr-4 py-3 rounded-full bg-[#25D366] hover:bg-[#1EBE5D] text-[#061826] shadow-2xl shadow-emerald-600/35 border border-white/25 transition-transform hover:scale-105 group">
        <span class="relative flex h-6 w-6 items-center justify-center shrink-0">
            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-white/50 opacity-75"></span>
            <svg class="relative w-6 h-6" viewBox="0 0 32 32" fill="currentColor" aria-hidden="true">
                <path d="M16.004 3.2C8.94 3.2 3.2 8.938 3.2 16c0 2.256.59 4.46 1.712 6.4L3.2 28.8l6.584-1.724A12.74 12.74 0 0016.004 28.8C23.066 28.8 28.8 23.062 28.8 16S23.066 3.2 16.004 3.2zm0 23.434a10.6 10.6 0 01-5.408-1.482l-.388-.23-3.908 1.024 1.044-3.81-.252-.4A10.58 10.58 0 015.37 16c0-5.864 4.77-10.634 10.634-10.634S26.638 10.136 26.638 16 21.868 26.634 16.004 26.634zm5.83-7.962c-.32-.16-1.89-.932-2.182-1.038-.294-.106-.508-.16-.722.16-.214.32-.826 1.038-1.014 1.252-.186.214-.374.24-.694.08-.32-.16-1.35-.498-2.572-1.586-.95-.848-1.592-1.894-1.778-2.214-.188-.32-.02-.494.14-.652.144-.144.32-.374.48-.56.16-.186.214-.32.32-.534.106-.214.054-.4-.026-.56-.08-.16-.722-1.738-.988-2.378-.26-.624-.524-.54-.722-.55h-.614c-.214 0-.56.08-.854.4-.294.32-1.12 1.094-1.12 2.668s1.148 3.094 1.308 3.308c.16.214 2.256 3.446 5.466 4.832.764.33 1.36.526 1.824.674.766.244 1.464.21 2.016.126.614-.092 1.89-.772 2.156-1.518.268-.748.268-1.388.188-1.52-.08-.134-.294-.214-.614-.374z"/>
            </svg>
        </span>
        <span class="text-left leading-tight">
            <span class="block text-[11px] font-extrabold tracking-tight">Hire an Agent</span>
            <span class="hidden sm:block text-[10px] font-semibold opacity-80">+255 659 699 101</span>
        </span>
    </a>

    <!-- Botpress AI Webchat Bubble -->
    <script src="https://vdk-viber-runtime-prod.bot.botpress.host/edge/webchat.js"></script>
    <script>
        fetch("https://vdk-viber-runtime-prod.bot.botpress.host/edge/bots/f7d25603-28da-4bdb-802e-325ee2310a42/config")
            .then((res) => res.json())
            .then(({ webchat }) =>
                VdkEdgeWebchat.mount({ ...webchat, mode: "bubble", baseUrl: "https://vdk-viber-runtime-prod.bot.botpress.host", botId: "f7d25603-28da-4bdb-802e-325ee2310a42" })
            )
            .catch(() => {});
    </script>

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

/**
 * Render a clean, 1-page A4 print-ready Managed Agency Brochure (/brochure) that can be saved as PDF
 * and forwarded directly to business owners on WhatsApp.
 */
function renderOasisSalesBrochurePage(PortalEngine $engine): void
{
    $plans = $engine->getActiveSubscriptionPlans();
    $whatsappUrl = 'https://wa.me/255659699101?text=' . rawurlencode('Habari! Nimeona brochure ya Oasis Calls Managed Call Operations — naomba Free 7-Day Managed Call Audit kwa biashara yangu.');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Oasis Calls — Hybrid Human + AI Call Operations Agency Brochure</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=4">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif; }
        @page { size: A4 portrait; margin: 10mm; }
        @media print {
            body { background: #fff !important; padding: 0 !important; }
            .no-print { display: none !important; }
            .brochure-sheet { box-shadow: none !important; border: none !important; margin: 0 !important; max-width: 100% !important; border-radius: 0 !important; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        }
    </style>
</head>
<body class="bg-slate-100 text-[#0B1F2E] py-6 px-4">
    <!-- Top Print / Share Bar -->
    <div class="no-print max-w-[820px] mx-auto mb-4 flex flex-wrap items-center justify-between gap-3">
        <a href="/" class="text-xs font-bold text-slate-600 hover:text-[#061826]">&larr; Back to Oasis Calls</a>
        <div class="flex items-center gap-2">
            <button type="button" onclick="window.print()" class="px-4 py-2 rounded-full bg-[#061826] hover:bg-slate-800 text-white text-xs font-extrabold shadow transition">
                Save as 1-Page PDF / Print
            </button>
            <a href="<?= htmlspecialchars($whatsappUrl) ?>" target="_blank" rel="noopener" class="px-4 py-2 rounded-full bg-[#25D366] hover:bg-[#1EBE5D] text-[#061826] text-xs font-extrabold shadow transition">
                WhatsApp +255 659 699 101
            </a>
        </div>
    </div>

    <!-- A4 1-Page Brochure Sheet -->
    <main class="brochure-sheet max-w-[820px] mx-auto bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden">
        <!-- Navy Header -->
        <div class="bg-[#061826] text-white px-7 py-6 flex flex-wrap items-center justify-between gap-4">
            <div class="space-y-1.5 max-w-lg">
                <div class="inline-flex items-center gap-2 text-[10px] font-bold uppercase tracking-widest text-[#38BDF8]">
                    <span class="w-2 h-2 rounded-full bg-[#25D366]"></span>
                    Oasis Technologies • Hybrid Human + AI Call Operations Agency
                </div>
                <h1 class="text-2xl sm:text-3xl font-extrabold leading-tight tracking-tight">
                    Hire a Call Operations Agent That <span class="text-[#38BDF8]">Recovers Every Missed Customer</span>.
                </h1>
                <p class="text-xs text-slate-300 leading-relaxed">
                    Done-for-you missed-call recovery, call recording auditing, and executive reporting on your existing Android office SIMs — <strong>zero dashboards to manage, zero PBX hardware</strong>.
                </p>
            </div>
            <div class="rounded-xl bg-white/10 border border-white/15 px-4 py-3 text-right shrink-0">
                <p class="text-[10px] uppercase tracking-wider text-[#38BDF8] font-bold">Risk-Free Trial</p>
                <p class="text-sm font-extrabold text-white">FREE 7-Day</p>
                <p class="text-xs font-semibold text-[#25D366]">Managed Call Audit</p>
            </div>
        </div>

        <div class="p-7 space-y-5">
            <!-- The Problem vs Managed Agent Deliverables -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="rounded-xl bg-rose-50 border border-rose-200/80 p-4">
                    <p class="text-[11px] font-extrabold uppercase tracking-wider text-rose-600 mb-2">Why Businesses Lose Revenue Daily</p>
                    <ul class="space-y-1.5 text-xs text-slate-700">
                        <li>• Hot buyers call your office SIM — nobody answers, and nobody follows up.</li>
                        <li>• Busy directors don't have time to log into dashboards or audit staff phones daily.</li>
                        <li>• Staff delete call logs or leave with the phone, wiping your client contacts.</li>
                        <li>• After-hours client calls ring unanswered with no automatic redirect or follow-up.</li>
                    </ul>
                </div>

                <div class="rounded-xl bg-sky-50 border border-sky-200/80 p-4">
                    <p class="text-[11px] font-extrabold uppercase tracking-wider text-[#0288D1] mb-2">What Your OasisTech Agent Does For You</p>
                    <ul class="space-y-1.5 text-xs text-slate-700">
                        <li>• <strong>24/7 Missed-Call Recovery:</strong> Automated WhatsApp &amp; BulkSMS follow-up within minutes.</li>
                        <li>• <strong>Human Call &amp; Recording Audits:</strong> OasisTech monitors staff quality, targets &amp; lost deals.</li>
                        <li>• <strong>Permanent 2:00 AM Archive:</strong> Staff cannot erase call history or call recordings.</li>
                        <li>• <strong>Executive Boss Briefings:</strong> Crisp daily/weekly reports delivered straight to you.</li>
                    </ul>
                </div>
            </div>

            <!-- 3-Step Done-For-You Onboarding -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                <div class="rounded-xl bg-slate-50 border border-slate-200 p-3.5">
                    <p class="font-extrabold text-[#061826]">1. Book Free 7-Day Audit</p>
                    <p class="text-slate-600 mt-1">We provision your client workspace and assign your dedicated OasisTech Call Operations Agent.</p>
                </div>
                <div class="rounded-xl bg-slate-50 border border-slate-200 p-3.5">
                    <p class="font-extrabold text-[#061826]">2. Pair Office Phones (2 Min)</p>
                    <p class="text-slate-600 mt-1">Scan our QR code on your existing Android SIM phones (Vodacom, Airtel, Yas, Halotel, Safaricom).</p>
                </div>
                <div class="rounded-xl bg-slate-50 border border-slate-200 p-3.5">
                    <p class="font-extrabold text-[#061826]">3. Receive Results Daily</p>
                    <p class="text-slate-600 mt-1">We recover missed leads, audit call quality &amp; targets, and send you clean executive reports.</p>
                </div>
            </div>

            <!-- Live Dynamic Managed Agency Retainer Packages -->
            <div>
                <div class="flex items-center justify-between mb-2.5">
                    <h2 class="text-sm font-extrabold text-[#061826] uppercase tracking-wider">Monthly Agent Retainer Packages (TZS)</h2>
                    <span class="text-[11px] font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2.5 py-0.5 rounded-full">Save 2 months on annual retainer • Cancel anytime</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <?php foreach (['starter', 'growth', 'enterprise'] as $code):
                        $p = $plans[$code] ?? null;
                        if (!$p) continue;
                        $isFeatured = ($code === 'growth');
                        $feats = is_array($p['features'] ?? null) ? array_slice($p['features'], 0, 3) : [];
                    ?>
                        <div class="rounded-xl p-4 border <?= $isFeatured ? 'bg-[#061826] text-white border-[#29B6F6]' : 'bg-white text-[#061826] border-slate-200' ?>">
                            <div class="flex items-center justify-between gap-1">
                                <p class="text-xs font-extrabold uppercase tracking-wider <?= $isFeatured ? 'text-[#38BDF8]' : 'text-slate-500' ?>"><?= htmlspecialchars((string) $p['name']) ?></p>
                                <?php if ($isFeatured): ?><span class="text-[9px] font-extrabold uppercase px-2 py-0.5 rounded-full bg-[#29B6F6] text-[#061826]">Most Popular</span><?php endif; ?>
                            </div>
                            <p class="text-xl font-extrabold mt-1">
                                TZS <?= number_format((float) $p['monthly_tzs']) ?>
                                <span class="text-[11px] font-medium <?= $isFeatured ? 'text-slate-300' : 'text-slate-500' ?>">/mo</span>
                            </p>
                            <ul class="mt-2.5 space-y-1 text-[11px] <?= $isFeatured ? 'text-slate-200' : 'text-slate-600' ?>">
                                <?php foreach ($feats as $ft): ?>
                                    <li>&#10003; <?= htmlspecialchars((string) $ft) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Ideal Industries -->
            <div class="rounded-xl bg-slate-50 border border-slate-200 px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-[11px]">
                <span class="font-extrabold text-[#061826]">Ideal for:</span>
                <span class="text-slate-600">Real Estate • Clinics &amp; Pharmacies • Car Dealers &amp; Hardware • Logistics &amp; Clearing • Tour Operators • Sales Teams</span>
            </div>

            <!-- Bottom Contact & Call to Action -->
            <div class="rounded-xl bg-gradient-to-r from-[#061826] to-[#0B2A42] text-white px-5 py-4 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-extrabold text-[#38BDF8] uppercase tracking-wider">Hire Your Agent • Start Your Free 7-Day Managed Call Audit</p>
                    <p class="text-sm font-bold mt-0.5">WhatsApp / Call: +255 659 699 101</p>
                    <p class="text-[11px] text-slate-300">Web: https://oasiscalls-production.up.railway.app • Companion App: Oasis Calls (Google Play)</p>
                </div>
                <div class="text-right text-[11px] text-slate-300">
                    <p class="font-bold text-white">Oasis Technologies</p>
                    <p>Dar es Salaam, Tanzania</p>
                    <p class="text-[#25D366] font-semibold">M-Pesa • Mixx by Yas • Airtel Money</p>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
    <?php
    exit;
}
