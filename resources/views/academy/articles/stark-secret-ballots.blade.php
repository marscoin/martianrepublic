<!DOCTYPE html>
<html lang="en">
<head>
<title>STARK Secret Ballots: Offline, Quantum-Safe Voting for a Martian Republic - The Academy</title>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="Why the Martian Republic is moving from live CoinShuffle mixing to hash-based STARK secret ballots: offline voting from anywhere on Mars, full-citizen anonymity sets, zero trusted setup, and quantum-safe ballot secrecy.">
<meta name="keywords" content="STARK voting, zk-STARK, secret ballot, CoinShuffle, post-quantum voting, Martian Republic, Marscoin, nullifier, IPFS, OP_RETURN, FRI, hash-based cryptography, v30">
<meta property="og:title" content="STARK Secret Ballots: Offline, Quantum-Safe Voting for a Martian Republic">
<meta property="og:description" content="How hash-based STARK proofs replace interactive CoinShuffle rounds with offline, quantum-safe anonymous voting anchored on Marscoin and IPFS.">
<meta property="og:image" content="https://martianrepublic.org/assets/academy/stark-secret-ballots.jpg">
<meta property="og:type" content="article">
<meta property="og:url" content="https://martianrepublic.org/academy/stark-secret-ballots">
<meta property="og:site_name" content="The Martian Republic">
<meta property="og:locale" content="en_US">
<meta property="article:published_time" content="2026-12-13">
<meta property="article:author" content="The Martian Republic">
<meta name="robots" content="index, follow">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="STARK Secret Ballots: Offline, Quantum-Safe Voting for a Martian Republic">
<meta name="twitter:description" content="How hash-based STARK proofs replace interactive CoinShuffle rounds with offline, quantum-safe anonymous voting anchored on Marscoin and IPFS.">
<meta name="twitter:image" content="https://martianrepublic.org/assets/academy/stark-secret-ballots.jpg">
<link rel="icon" type="image/png" href="https://martianrepublic.org/assets/favicon.ico">
<link rel="canonical" href="https://martianrepublic.org/academy/stark-secret-ballots">
@verbatim
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "Article",
  "headline": "STARK Secret Ballots: Offline, Quantum-Safe Voting for a Martian Republic",
  "description": "Why the Martian Republic is moving from live CoinShuffle mixing to hash-based STARK secret ballots: offline voting from anywhere on Mars, full-citizen anonymity sets, zero trusted setup, and quantum-safe ballot secrecy.",
  "image": "https://martianrepublic.org/assets/academy/stark-secret-ballots.jpg",
  "datePublished": "2026-12-13",
  "author": { "@type": "Organization", "name": "The Martian Republic" },
  "publisher": {
    "@type": "Organization",
    "name": "The Martian Republic",
    "url": "https://martianrepublic.org",
    "logo": { "@type": "ImageObject", "url": "https://martianrepublic.org/assets/favicon.ico" }
  },
  "mainEntityOfPage": "https://martianrepublic.org/academy/stark-secret-ballots"
}
</script>
@endverbatim

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Chakra+Petch:wght@400;500;600;700&family=DM+Sans:ital,wght@0,400;0,500;0,600;1,400&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />
<link rel="stylesheet" href="/assets/landing/css/bootstrap.min.css">

<style>
:root {
  --mr-void: #06060c;
  --mr-dark: #0c0c16;
  --mr-surface: #12121e;
  --mr-surface-raised: #1a1a2a;
  --mr-border: rgba(255,255,255,0.06);
  --mr-border-bright: rgba(255,255,255,0.12);
  --mr-text: #e0dfe6;
  --mr-text-dim: #8a8998;
  --mr-text-faint: #5a5968;
  --mr-mars: #c84125;
  --mr-mars-glow: #e05535;
  --mr-cyan: #00e4ff;
  --mr-cyan-dim: rgba(0,228,255,0.15);
  --mr-green: #34d399;
  --mr-amber: #d4a44a;
  --mr-red: #ef4444;
  --mr-font-display: 'Chakra Petch', sans-serif;
  --mr-font-body: 'DM Sans', sans-serif;
  --mr-font-serif: 'DM Sans', sans-serif;
  --mr-font-mono: 'JetBrains Mono', monospace;
}

*, *::before, *::after { box-sizing: border-box; }
html { scroll-behavior: smooth; }
body {
  margin: 0; padding: 0;
  background: var(--mr-void);
  color: var(--mr-text);
  font-family: var(--mr-font-body);
  font-size: 16px;
  line-height: 1.7;
  -webkit-font-smoothing: antialiased;
}
a { color: var(--mr-cyan); transition: all 0.3s ease; text-decoration: none; }
a:hover { color: var(--mr-amber); text-decoration: none; }
img { max-width: 100%; height: auto; }

/* ---- NAV ---- */
.mr-nav {
  position: fixed; top: 0; left: 0; right: 0; z-index: 1000;
  background: rgba(6,6,12,0.85);
  backdrop-filter: blur(20px);
  border-bottom: 1px solid var(--mr-border);
  padding: 16px 0;
}
.mr-nav .nav-inner { max-width: 1200px; margin: 0 auto; padding: 0 24px; display: flex; align-items: center; justify-content: space-between; }
.mr-nav-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; }
.mr-nav-brand img { width: 42px; height: 42px; border-radius: 50%; }
.mr-nav-brand span { font-family: var(--mr-font-display); font-weight: 700; font-size: 15px; color: #fff; letter-spacing: 0.5px; text-transform: uppercase; }
.mr-nav-links { display: flex; align-items: center; gap: 28px; }
.mr-nav-links a { color: var(--mr-text-dim); font-size: 14px; font-weight: 500; }
.mr-nav-links a:hover { color: #fff; }
.mr-nav-cta {
  background: var(--mr-mars); color: #fff !important;
  padding: 8px 20px; border-radius: 6px;
  font-family: var(--mr-font-display); font-weight: 600; font-size: 13px; letter-spacing: 0.5px;
}
.mr-nav-cta:hover { background: var(--mr-mars-glow); color: #fff !important; }

/* ---- READING PROGRESS BAR ---- */
.reading-progress {
  position: fixed;
  top: 64px; left: 0; right: 0;
  height: 3px;
  background: var(--mr-dark);
  z-index: 999;
}
.reading-progress-bar {
  height: 100%;
  background: linear-gradient(90deg, var(--mr-mars), var(--mr-cyan));
  width: 0%;
  transition: width 0.1s ease;
}

/* ---- ARTICLE HERO ---- */
.article-hero {
  padding: 120px 0 48px;
  max-width: 820px;
  margin: 0 auto;
  padding-left: 24px;
  padding-right: 24px;
}
.article-breadcrumb {
  font-family: var(--mr-font-mono);
  font-size: 12px;
  letter-spacing: 1px;
  margin-bottom: 32px;
}
.article-breadcrumb a { color: var(--mr-text-dim); }
.article-breadcrumb a:hover { color: var(--mr-cyan); }
.article-breadcrumb span { color: var(--mr-text-faint); margin: 0 8px; }
.article-tag-hero {
  font-family: var(--mr-font-mono);
  font-size: 11px;
  letter-spacing: 2px;
  text-transform: uppercase;
  padding: 4px 14px;
  border-radius: 4px;
  display: inline-block;
  margin-bottom: 20px;
  background: rgba(0,228,255,0.15);
  color: var(--mr-cyan);
}
.article-hero h1 {
  font-family: var(--mr-font-display);
  font-size: clamp(28px, 4vw, 44px);
  font-weight: 700;
  line-height: 1.15;
  margin: 0 0 20px;
  letter-spacing: -0.5px;
  color: #fff;
}
.article-hero-meta {
  display: flex;
  align-items: center;
  gap: 20px;
  font-family: var(--mr-font-mono);
  font-size: 12px;
  color: var(--mr-text-faint);
  flex-wrap: wrap;
}
.article-hero-meta i { margin-right: 4px; }

/* ---- FULL-BLEED HERO IMAGE ---- */
.article-hero-image {
  width: 100vw;
  margin-left: calc(-50vw + 50%);
  margin-top: 40px;
  margin-bottom: 0;
  background: var(--mr-dark);
  display: flex;
  align-items: center;
  justify-content: center;
}
.article-hero-image img {
  width: 100%;
  max-width: 1100px;
  height: auto;
  display: block;
}

/* ---- ARTICLE CONTENT ---- */
.article-content {
  max-width: 720px;
  margin: 0 auto;
  padding: 48px 24px 80px;
}
.article-content p {
  font-family: var(--mr-font-body);
  font-size: 18px;
  line-height: 1.75;
  color: var(--mr-text-dim);
  margin-bottom: 24px;
}
.article-content h2 {
  font-family: var(--mr-font-display);
  font-size: 28px;
  font-weight: 700;
  color: #fff;
  margin: 56px 0 20px;
  padding-top: 32px;
  border-top: 1px solid var(--mr-border);
}
.article-content h3 {
  font-family: var(--mr-font-display);
  font-size: 20px;
  font-weight: 700;
  color: #fff;
  margin: 40px 0 16px;
}
.article-content strong { color: #fff; }
.article-content em { color: var(--mr-text-dim); font-family: var(--mr-font-body); }
.article-content code {
  font-family: var(--mr-font-mono);
  font-size: 14px;
  color: var(--mr-cyan);
  background: var(--mr-surface);
  padding: 2px 6px;
  border-radius: 4px;
  border: 1px solid var(--mr-border);
}

/* ---- Callout Box ---- */
.callout {
  background: var(--mr-surface);
  border: 1px solid var(--mr-border);
  border-left: 3px solid var(--mr-cyan);
  border-radius: 0 10px 10px 0;
  padding: 24px 28px;
  margin: 32px 0;
}
.callout p { font-family: var(--mr-font-body); font-size: 15px; margin-bottom: 8px; }
.callout p:last-child { margin-bottom: 0; }
.callout.mars-red { border-left-color: var(--mr-mars); }
.callout.green { border-left-color: var(--mr-green); }
.callout.amber { border-left-color: var(--mr-amber); }

/* ---- Stat Strip ---- */
.stat-grid {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 16px;
  margin: 32px 0;
}
.stat-box {
  background: var(--mr-surface);
  border: 1px solid var(--mr-border);
  border-radius: 10px;
  padding: 20px;
}
.stat-box .stat-num {
  font-family: var(--mr-font-display);
  font-size: 24px;
  font-weight: 700;
  color: #fff;
  line-height: 1.15;
  margin-bottom: 6px;
}
.stat-box.cyan .stat-num { color: var(--mr-cyan); }
.stat-box.mars .stat-num { color: var(--mr-mars-glow); }
.stat-box.green .stat-num { color: var(--mr-green); }
.stat-box .stat-label {
  font-family: var(--mr-font-mono);
  font-size: 11px;
  letter-spacing: 1px;
  text-transform: uppercase;
  color: var(--mr-text-faint);
}

/* ---- Step Cards ---- */
.step-card {
  background: var(--mr-surface);
  border: 1px solid var(--mr-border);
  border-radius: 10px;
  padding: 28px;
  margin: 24px 0;
  position: relative;
  overflow: hidden;
}
.step-card::before {
  content: '';
  position: absolute;
  top: 0; left: 0; bottom: 0;
  width: 4px;
  background: var(--mr-cyan);
}
.step-card.mars::before { background: var(--mr-mars); }
.step-card.green::before { background: var(--mr-green); }
.step-card.amber::before { background: var(--mr-amber); }
.step-card .step-number {
  font-family: var(--mr-font-display);
  font-size: 36px;
  font-weight: 700;
  color: rgba(0,228,255,0.15);
  line-height: 1;
  margin-bottom: 8px;
}
.step-card.mars .step-number { color: rgba(200,65,37,0.15); }
.step-card.green .step-number { color: rgba(52,211,153,0.15); }
.step-card.amber .step-number { color: rgba(212,164,74,0.15); }
.step-card h4 {
  font-family: var(--mr-font-display);
  font-size: 18px;
  font-weight: 700;
  margin: 0 0 8px;
  color: var(--mr-cyan);
}
.step-card.mars h4 { color: var(--mr-mars-glow); }
.step-card.green h4 { color: var(--mr-green); }
.step-card.amber h4 { color: var(--mr-amber); }
.step-card p {
  font-family: var(--mr-font-body);
  font-size: 15px;
  color: var(--mr-text-dim);
  line-height: 1.7;
  margin-bottom: 0;
}
.step-card .step-detail {
  margin-top: 12px;
  padding: 12px 16px;
  background: var(--mr-dark);
  border-radius: 6px;
  font-family: var(--mr-font-mono);
  font-size: 12px;
  color: var(--mr-text-dim);
  line-height: 1.7;
  overflow-x: auto;
}

/* ---- Comparison Table ---- */
.compare-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  margin: 32px 0;
  background: var(--mr-surface);
  border: 1px solid var(--mr-border);
  border-radius: 10px;
  overflow: hidden;
}
.compare-table thead th {
  font-family: var(--mr-font-mono);
  font-size: 10px;
  letter-spacing: 2px;
  text-transform: uppercase;
  color: var(--mr-text-dim);
  background: var(--mr-dark);
  padding: 14px 14px;
  text-align: left;
  border-bottom: 1px solid var(--mr-border);
}
.compare-table tbody td {
  padding: 14px 14px;
  font-size: 14px;
  color: var(--mr-text);
  border-bottom: 1px solid var(--mr-border);
  vertical-align: top;
}
.compare-table tbody tr:last-child td { border-bottom: none; }
.compare-table .mono {
  font-family: var(--mr-font-mono);
  font-size: 12.5px;
}
.compare-table .system-name {
  font-family: var(--mr-font-display);
  font-weight: 700;
  font-size: 14px;
}
.compare-table .mr-highlight {
  background: rgba(0,228,255,0.05);
}

/* ---- Protocol Flow Diagram ---- */
.protocol-flow {
  background: var(--mr-surface);
  border: 1px solid var(--mr-border);
  border-radius: 10px;
  padding: 28px;
  margin: 32px 0;
  overflow-x: auto;
}
.protocol-flow .flow-title {
  font-family: var(--mr-font-display);
  font-size: 14px;
  font-weight: 700;
  color: var(--mr-cyan);
  text-transform: uppercase;
  letter-spacing: 1.5px;
  margin-bottom: 20px;
}
.flow-stack {
  font-family: var(--mr-font-mono);
  font-size: 13px;
  line-height: 2.1;
  color: var(--mr-text-dim);
}
.flow-stack .flow-layer {
  display: flex;
  align-items: baseline;
  gap: 12px;
  flex-wrap: wrap;
}
.flow-stack .flow-arrow {
  color: var(--mr-cyan);
  font-size: 11px;
  margin: 2px 0 2px 16px;
}
.flow-stack .flow-label {
  color: var(--mr-text-faint);
  font-size: 10px;
  letter-spacing: 1px;
  text-transform: uppercase;
  min-width: 115px;
}
.flow-stack .flow-component {
  color: #fff;
}
.flow-stack .flow-protocol {
  color: var(--mr-cyan);
  font-size: 11.5px;
}

/* ---- Inline Article Image ---- */
.article-image {
  margin: 36px 0;
  border-radius: 10px;
  overflow: hidden;
  border: 1px solid var(--mr-border);
}
.article-image img {
  width: 100%;
  display: block;
}
.article-image-caption {
  padding: 12px 16px;
  background: var(--mr-surface);
  font-family: var(--mr-font-mono);
  font-size: 12px;
  color: var(--mr-text-faint);
  line-height: 1.5;
}

/* ---- Blockquote ---- */
.article-content blockquote {
  border-left: 3px solid var(--mr-mars);
  margin: 32px 0;
  padding: 16px 24px;
  background: var(--mr-surface);
  border-radius: 0 8px 8px 0;
}
.article-content blockquote p {
  font-family: var(--mr-font-body);
  font-style: italic;
  color: var(--mr-text-dim);
  font-size: 16px;
  margin-bottom: 0;
}

/* ---- Lists ---- */
.article-content ul, .article-content ol {
  padding-left: 24px;
  margin-bottom: 24px;
}
.article-content li {
  font-family: var(--mr-font-body);
  font-size: 16px;
  line-height: 1.8;
  color: var(--mr-text);
  margin-bottom: 8px;
}

/* ---- Continue Reading ---- */
.continue-reading {
  max-width: 720px;
  margin: 0 auto;
  padding: 0 24px 80px;
  border-top: 1px solid var(--mr-border);
  padding-top: 48px;
}
.continue-reading h3 {
  font-family: var(--mr-font-display);
  font-size: 16px;
  letter-spacing: 2px;
  text-transform: uppercase;
  color: var(--mr-text-dim);
  margin-bottom: 24px;
}
.continue-card {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 20px;
  background: var(--mr-surface);
  border: 1px solid var(--mr-border);
  border-radius: 8px;
  margin-bottom: 12px;
  transition: all 0.3s ease;
}
.continue-card:hover { border-color: var(--mr-border-bright); transform: translateX(4px); }
.continue-card-title { font-family: var(--mr-font-display); font-size: 15px; font-weight: 600; color: #fff; }
.continue-card-arrow { color: var(--mr-cyan); font-size: 14px; }

/* ---- FOOTER ---- */
.mr-footer {
  background: var(--mr-dark);
  padding: 60px 0 30px;
  border-top: 1px solid var(--mr-border);
}
.mr-footer-inner {
  max-width: 1200px; margin: 0 auto; padding: 0 24px;
  display: flex; justify-content: space-between; align-items: center;
}
.mr-footer-copy { font-size: 13px; color: var(--mr-text-faint); }
.mr-footer-links { display: flex; gap: 24px; }
.mr-footer-links a { color: var(--mr-text-faint); font-size: 13px; }
.mr-footer-links a:hover { color: #fff; }

@media (max-width: 768px) {
  .article-hero-meta { flex-direction: column; align-items: flex-start; gap: 8px; }
  .stat-grid { grid-template-columns: 1fr; }
  .compare-table { font-size: 12px; }
  .compare-table tbody td, .compare-table thead th { padding: 10px 8px; }
  .flow-stack .flow-label { min-width: 80px; font-size: 9px; }
}
</style>
</head>

<body>

<!-- NAV -->
<nav class="mr-nav">
  <div class="nav-inner">
    <a href="/" class="mr-nav-brand">
      <img src="/assets/landing/img/logomarscoinwallet.png" alt="Martian Republic">
      <span>Martian Republic</span>
    </a>
    <div class="mr-nav-links">
      <a href="/">Home</a>
      <a href="/academy" style="color:#fff;">Academy</a>
      <a href="/congress/all">Congress</a>
      <a href="/login">Login</a>
      <a href="/signup" class="mr-nav-cta">Become a Citizen</a>
    </div>
  </div>
</nav>

<!-- READING PROGRESS -->
<div class="reading-progress">
  <div class="reading-progress-bar" id="progress-bar"></div>
</div>

<!-- ARTICLE HERO -->
<header class="article-hero">
  <div class="article-breadcrumb">
    <a href="/">Home</a><span>/</span><a href="/academy">Academy</a><span>/</span><a href="/academy">Governance &amp; Cryptography</a><span>/</span><span style="color:var(--mr-text);">STARK Secret Ballots</span>
  </div>
  <span class="article-tag-hero">Governance &amp; Cryptography</span>
  <h1>STARK Secret Ballots: Offline, Quantum-Safe Voting for a Martian Republic</h1>
  <div class="article-hero-meta">
    <span><i class="fa-solid fa-clock"></i> 15 min read</span>
    <span><i class="fa-solid fa-calendar"></i> December 2026</span>
    <span><i class="fa-solid fa-signal"></i> Roadmap &bull; v30.0</span>
    <span><i class="fa-solid fa-user-secret"></i> Zero-Knowledge Privacy</span>
  </div>
</header>

<!-- FULL-BLEED HERO IMAGE -->
<div class="article-hero-image">
  <img src="/assets/academy/stark-secret-ballots.jpg?v=2" alt="A subterranean Martian voting hall carved from rust-red regolith with frosted teal voting alcoves, a dark bronze and smoked-glass ballot urn, and a circular arch opening onto Martian canyon cliffs">
</div>

<!-- ARTICLE BODY -->
<article class="article-content">

<p>A public blockchain is brilliant at counting votes and terrible at keeping them secret. Anyone with an internet connection can read a ledger, see which address voted YES on a budget bill, and follow that address back to a real person. In a colony of two hundred people who share air ducts and water recyclers, public voting turns every ballot into a social test. Secret ballots are what make free democracy possible.</p>

<p>Today, the Martian Republic protects ballot secrecy with <strong>CoinShuffle</strong>, a live cryptographic mixing protocol that breaks the link between your civic address and your anonymous ballot. CoinShuffle proved that secret voting works on a plain Bitcoin-style chain without smart contracts. It also taught us where live mixing hits its ceiling &mdash; especially once Marscoin moves to post-quantum signatures and once citizens vote across Martian distances.</p>

<p>That is why our next major governance upgrade (targeted for the <strong>v30.0</strong> wave after Marscoin Core <code>v29.0</code> activates on mainnet) replaces the live CoinShuffle ballot server with <strong>hash-based STARK secret ballots</strong>. You generate a mathematical proof offline on your phone or rover tablet, hand a tiny anchor to any relay node, and cast a 100% verifiable, quantum-safe anonymous vote &mdash; without waiting for another voter to come online.</p>

<div class="stat-grid">
  <div class="stat-box cyan">
    <div class="stat-num">100% Offline</div>
    <div class="stat-label">No Live Shuffle Server Needed</div>
  </div>
  <div class="stat-box mars">
    <div class="stat-num">Pure Hashes</div>
    <div class="stat-label">Zero Elliptic Curves &bull; Zero Trusted Setup</div>
  </div>
  <div class="stat-box green">
    <div class="stat-num">Full Republic</div>
    <div class="stat-label">Anonymity Set = Every Citizen</div>
  </div>
</div>

<h2>1. What We Have Today: CoinShuffle and Why It Worked</h2>

<p>As detailed in <a href="/academy/coinshuffle-secret-ballots">CoinShuffle: Secret Ballots on a Public Blockchain</a>, the Republic's first secret-ballot protocol works like a digital polling booth curtain. A group of citizens connect to a coordination server at the same time, wrap their fresh anonymous ballot addresses inside layers of onion encryption, take turns peeling off one layer and shuffling the list, and jointly sign a CoinJoin transaction that funds all of those anonymous addresses together.</p>

<p>Once that joint transaction confirms, every citizen holds an unmarked ballot funded by the group. An observer can see that Astra, Lennart, and Valles all picked up ballots, but nobody can tell which ballot belongs to whom. As long as one voter in the room is honest, the mapping is broken.</p>

<p>CoinShuffle got the Republic off the ground because it needed no fancy consensus rules and no smart-contract virtual machine. Yet four real-world limits start pinching as soon as you try to scale it to a post-quantum chain and a real Martian settlement:</p>

<ul>
  <li><strong>Everyone has to be online at the same moment.</strong> CoinShuffle is a live relay race over a WebSocket server. If fifteen voters enter a round and one loses signal behind a canyon wall or closes their phone, the round stalls and has to restart. On Mars, where dust storms, power rationing, and field traverses break live links for hours at a time, synchronous voting is fragile.</li>
  <li><strong>Small rooms mean small privacy.</strong> If only three citizens happen to log in during the evening shuffle window, an observer already knows your vote came from one of those three people.</li>
  <li><strong>Post-quantum signatures break big CoinJoins.</strong> In Marscoin Core <code>v29.0</code>, a quantum-safe <code>SLH-DSA</code> signature is <strong>7,857 bytes</strong> instead of 72 bytes. Combine fifty voters' post-quantum inputs into one joint CoinShuffle transaction and you blast right past the <code>400,000</code> weight-unit standard transaction limit.</li>
  <li><strong>Recorded onion layers can be cracked later.</strong> Classical RSA or elliptic-curve encryption used during a live shuffle is vulnerable to a future quantum computer. An attacker who logs network traffic today could decrypt old shuffle rounds years from now and reveal how citizens voted in the past.</li>
</ul>

<div class="callout amber">
  <p><strong>How we bridge the gap right now:</strong> While <code>v29.0</code> activates on mainnet and STARK voting is under construction, CoinShuffle keeps running live in Congress. As an interim upgrade for post-quantum wallets, the ballot server swaps plain RSA onion wrapping for hybrid <code>ML-KEM-768</code> encryption and caps PQ CoinShuffle rounds at 16&ndash;32 inputs so transactions stay comfortably under the standard weight limit.</p>
</div>

<h2>2. Why STARKs &mdash; and Why Not zk-SNARKs?</h2>

<p>If you have read <a href="/academy/op-return-blockchain-notarization">OP_RETURN: How the Martian Republic Writes History Into the Blockchain</a>, you might remember a blunt warning in the Academy: keep the Republic's civic records out of opaque smart contracts and beware of elliptic-curve zk-SNARKs.</p>

<p>That criticism was aimed at two real problems with SNARKs: first, most zk-SNARKs rely on <strong>elliptic-curve pairings</strong>, which Shor's algorithm breaks once a large quantum computer arrives; second, many SNARK designs require a <strong>trusted setup ceremony</strong> where participants generate secret parameters ("toxic waste") and promise to delete them. If anyone secretly kept that waste, they could print valid-looking fake votes out of thin air and nobody would ever spot the counterfeit ballots.</p>

<p><strong>Hash-based STARKs</strong> (Scalable Transparent Arguments of Knowledge) throw both of those weaknesses overboard:</p>

<table class="compare-table">
<thead>
<tr>
  <th>Voting System</th>
  <th>Works Offline?</th>
  <th>Anonymity Set</th>
  <th>Quantum-Safe?</th>
  <th>Trusted Setup?</th>
  <th>Security Basis</th>
</tr>
</thead>
<tbody>
<tr>
  <td class="system-name">Public On-Chain Voting</td>
  <td class="mono">Yes</td>
  <td class="mono" style="color:var(--mr-red);">None (1)</td>
  <td class="mono">With PQ keys</td>
  <td class="mono">No</td>
  <td>Signature scheme only</td>
</tr>
<tr>
  <td class="system-name">CoinShuffle (Current)</td>
  <td class="mono" style="color:var(--mr-amber);">No (live rounds)</td>
  <td class="mono">3&ndash;32 online peers</td>
  <td class="mono">Needs PQ onion</td>
  <td class="mono">No</td>
  <td>Live permutation + encryption</td>
</tr>
<tr>
  <td class="system-name">zk-SNARK / MACI</td>
  <td class="mono">Yes</td>
  <td class="mono">All citizens</td>
  <td class="mono" style="color:var(--mr-red);">No (elliptic pairings)</td>
  <td class="mono" style="color:var(--mr-red);">Often yes</td>
  <td>Pairing-friendly elliptic curves</td>
</tr>
<tr class="mr-highlight">
  <td class="system-name" style="color:var(--mr-cyan);">Hash-Based STARK (v30.0)</td>
  <td class="mono" style="color:var(--mr-green);"><strong>Yes (100% async)</strong></td>
  <td class="mono" style="color:var(--mr-green);"><strong>All citizens</strong></td>
  <td class="mono" style="color:var(--mr-green);"><strong>Yes</strong></td>
  <td class="mono" style="color:var(--mr-green);"><strong>No (transparent)</strong></td>
  <td><strong>SHA-256 / BLAKE3 hashes only</strong></td>
</tr>
</tbody>
</table>

<p>Notice how well this matches Marscoin's post-quantum philosophy from <a href="/academy/post-quantum-marscoin">Post-Quantum Marscoin</a>. Our <code>v29.0</code> spending signatures (<code>SLH-DSA</code>) rely on hash functions alone, with zero elliptic curves and zero lattice bets. Hash-based STARK proofs (built on Merkle trees and FRI polynomial commitments over SHA-256 or BLAKE3) rest on that identical foundation. The "T" in STARK stands for <strong>Transparent</strong>: every parameter comes from public randomness, so there is no secret ceremony to trust.</p>

<p>Equally important, we don't hide the election behind opaque smart contracts. Citizenship rolls (<code>CT_</code>), proposals, and final YES/NO/ABSTAIN vote tallies stay plain, human-readable <code>OP_RETURN</code> and IPFS records that any citizen can inspect. The STARK proof hides one fact and nothing else: which citizen on the roll cast which ballot.</p>

<h2>3. How a STARK Secret Ballot Works (No PhD Required)</h2>

<p>Before looking at the bytes, picture a real-world analogy. When a vote opens, Congress pins an official list of registered Martian citizens to a bulletin board, except instead of names, the board lists each citizen's locked mailbox number. You hold the secret key to one mailbox on that board, and nobody knows which number is yours.</p>

<p>To vote on Proposal #42, you walk into a private booth and generate two things: a <strong>single-use serial number</strong> made by scrambling your secret key together with the number "42," and a <strong>mathematical certificate</strong> (the STARK proof) proving three facts: your mailbox really is on the board, that serial number really comes from your mailbox and Proposal #42, and your chosen vote (YES, NO, or ABSTAIN) is sealed inside the proof.</p>

<p>Then you hand that certificate and serial number to a passing courier who drops it in the public ballot box. Nobody knows who you are. If you try to vote a second time on Proposal #42, your secret key and "42" produce the identical serial number, so every counter throws the duplicate out on sight. And if the courier tries to change your YES to a NO before it reaches the box, the mathematical certificate breaks immediately.</p>

<div class="article-image">
  <img src="/assets/academy/stark-proof-sanctuary.jpg" alt="A lone silhouetted Martian citizen holding a glowing cyan geometric proof crystal inside a dark basalt sanctuary beneath a vaulted amber constellation representing the citizen Merkle roll">
  <div class="article-image-caption">One citizen, one proof against the entire Republic's citizen Merkle roll (R_P) &mdash; generated offline, verifiable by anyone, traceable to no one.</div>
</div>

<div class="protocol-flow">
  <div class="flow-title">WO-046 Architecture: Hash-Based STARK Anonymous Voting ("PQ Semaphore")</div>
  <div class="flow-stack">
    <div class="flow-layer">
      <span class="flow-label">1. One-Time Setup</span>
      <span class="flow-component">Citizen publishes VC_&lt;H(s)&gt; on-chain</span>
      <span class="flow-protocol">s derived from wpq() PQ HD wallet</span>
    </div>
    <div class="flow-arrow">&darr; Proposal P opens at snapshot block H_snap</div>
    <div class="flow-layer">
      <span class="flow-label">2. Citizen Roll</span>
      <span class="flow-component">Deterministic Merkle root R_P of all active VC_ leaves</span>
      <span class="flow-protocol">Anonymity set = every citizen</span>
    </div>
    <div class="flow-arrow">&darr; Voter generates proof offline on phone / laptop / rover (&lt;5 seconds)</div>
    <div class="flow-layer">
      <span class="flow-label">3. STARK Proof</span>
      <span class="flow-component">FRI/STARK (~40&ndash;100 KB, SHA-256 / BLAKE3 only)</span>
      <span class="flow-protocol">Proves H(s) &isin; R_P &bull; nullifier = H(s || P) &bull; bound choice</span>
    </div>
    <div class="flow-arrow">&darr; Pin proof to IPFS (cid) &rarr; hand anchor to any stateless fee relayer</div>
    <div class="flow-layer">
      <span class="flow-label">4. Public Anchor</span>
      <span class="flow-component">OP_RETURN: VS_&lt;proposal_id&gt;_&lt;nullifier&gt;_&lt;Y|N|A&gt;_&lt;cid&gt;</span>
      <span class="flow-protocol">Any node verifies proof &amp; enforces 1 vote per nullifier</span>
    </div>
  </div>
</div>

<div class="step-card">
  <div class="step-number">01</div>
  <h4>Publish a Voting Commitment Once (<code>VC_</code>)</h4>
  <p>After passing citizenship endorsement (<code>CT_</code>), a citizen's wallet derives a secret voting trapdoor <code>s</code> from their hash-only post-quantum HD tree (<code>wpq()</code>) and broadcasts a tiny <code>OP_RETURN</code> record containing its hash: <code>VC_&lt;H(s)&gt;</code>. That single step registers you for every future vote in the Republic without ever revealing <code>s</code>.</p>
  <div class="step-detail">OP_RETURN: VC_9f84b2c1...  (32-byte hash commitment, linked to verified CT_ citizen)</div>
</div>

<div class="step-card mars">
  <div class="step-number">02</div>
  <h4>Freeze the Official Roll at the Proposal Block (<code>R_P</code>)</h4>
  <p>When Proposal <code>P</code> opens at block height <code>H_snap</code>, every wallet and node computes the identical sorted Merkle tree over all active citizens' <code>VC_</code> hashes up to that block. Its top hash, <code>R_P</code>, is the official voter roll for that proposal. No server can sneak in fake voters or drop a citizen's commitment because everyone computes <code>R_P</code> from the public Marscoin chain.</p>
  <div class="step-detail">R_P = MerkleRoot( sorted VC_ commitments of all active citizens at block H_snap )</div>
</div>

<div class="step-card green">
  <div class="step-number">03</div>
  <h4>Generate an Offline Hash-Based STARK Proof</h4>
  <p>Whenever you feel like voting &mdash; at home, on a phone, or offline inside a pressurized rover far from base &mdash; your wallet runs a pure-hash FRI/STARK prover (such as Winterfell or Plonky3 over SHA-256 or BLAKE3). In a few seconds, it builds a 40&ndash;100 KB proof certifying three things: (a) <code>H(s)</code> is a real leaf in <code>R_P</code>, (b) <code>nullifier = H(s || P)</code> matches your secret and the proposal ID, and (c) your vote choice (<code>Y</code>, <code>N</code>, or <code>A</code>) is bound into the proof transcript so nobody can tamper with it.</p>
  <div class="step-detail">Public outputs: (R_P, proposal_id, nullifier, choice)  |  Private witness: (s, Merkle path)</div>
</div>

<div class="step-card amber">
  <div class="step-number">04</div>
  <h4>Pin to IPFS and Submit Through Any Stateless Fee Relayer (<code>VS_</code>)</h4>
  <p>Why not pay the Marscoin transaction fee directly from your own civic wallet? Because paying from your own address would link the vote right back to you! Instead, your wallet pins the 40&ndash;100 KB proof to IPFS (getting content ID <code>cid</code>) and hands the tiny <code>VS_</code> anchor to <strong>any stateless fee relayer</strong> &mdash; a public habitat node, a community faucet, or a friend's wallet. The relayer pays the tiny mining fee and posts the anchor on-chain. It can't learn who you are, and it can't alter your vote without invalidating the proof.</p>
  <div class="step-detail">OP_RETURN: VS_42_a71c9e04..._Y_bafybeigdyr...  (verified against R_P; 1 vote per nullifier)</div>
</div>

<h2>4. What Makes This So Cool for Mars</h2>

<p>Moving from live shuffles to hash-based STARKs isn't just a cryptography upgrade. It unlocks four properties that fit a real frontier civilization like a glove:</p>

<ul>
  <li><strong>Vote offline across light-speed delays and radio blackouts.</strong> A geologist driving a rover eighty kilometers out in Jezero Crater can generate a valid ballot proof on a tablet with zero signal, cache it locally, and beam it up the next time a relay satellite passes overhead. No live session, no aborted rounds, and no central ballot coordinator to go down.</li>
  <li><strong>Maximum anonymity from the very first ballot.</strong> With CoinShuffle, your privacy depended on how many other voters happened to log in during your 5-minute window. With STARK snapshots, even if you are the very first citizen to vote on a brand-new proposal, your ballot blends into the entire registered Republic.</li>
  <li><strong>Zero consensus bloat on the Marscoin blockchain.</strong> Freezing a complex zero-knowledge verifier into <code>marscoind</code> consensus rules would be risky and heavy. Because <code>VS_</code> anchors are plain <code>OP_RETURN</code> pointers and the 40&ndash;100 KB STARK proofs live on IPFS, full nodes stay lean while every citizen's wallet, explorer, and Congress tracker downloads and checks every ballot independently.</li>
  <li><strong>Future-proof privacy ("harvest now, decrypt never").</strong> Because the proof contains zero RSA ciphertexts and zero elliptic curves, an adversary with a quantum computer forty years from now still won't be able to de-anonymize how you voted in 2027.</li>
</ul>

<div class="callout green">
  <p><strong>Direct wallet voting with no web server required:</strong> Pairing STARK ballots (<code>WO-046</code>) with our upcoming optional <code>-civicindex=1</code> node index (<code>WO-045</code>) means future versions of <code>marscoin-qt</code>, Electrum-Mars, and MarsWallet will let citizens browse active bills and cast anonymous STARK ballots directly from their wallet, even if every web server on Mars goes offline.</p>
</div>

<h2>5. When Is It Coming?</h2>

<p>STARK voting is already mapped out in the Marscoin post-quantum engineering plan (work order <code>WO-046</code>, with the <code>VC_</code> and <code>VS_</code> prefixes already reserved in Marscoin Core's <code>doc/op-return-registry.md</code>). It rolls out right behind Stage 1:</p>

<ol>
  <li><strong>Stage 1 &mdash; Now through January 11, 2027 (<code>v29.0</code>, block <code>3,642,000</code>):</strong> Mainnet activates <code>mars1z&hellip;</code> post-quantum addresses and pure-hash <code>wpq()</code> HD wallets. That gives every citizen the hash-only key tree that future <code>VC_</code> voting secrets derive from. Live votes in Congress keep running on CoinShuffle, upgraded with post-quantum <code>ML-KEM-768</code> onion wrapping for <code>v29.0</code> wallets.</li>
  <li><strong>Policy &amp; Indexing Prep (early 2027, no fork needed):</strong> Raise Marscoin Core's mempool <code>OP_RETURN</code> relay policy from <code>83</code> to <code>256</code> bytes so full <code>VS_</code> anchors and modern CIDv1 IPFS hashes relay easily, and add optional <code>-civicindex=1</code> indexing inside <code>marscoind</code> for reorg-safe civic record lookups.</li>
  <li><strong>Stage 2 Governance Wave &mdash; <code>v30.0</code> (<code>martianrepublic</code> &amp; <code>MarsWallet</code>):</strong> Ship one-click <code>VC_</code> citizen registration, fast mobile/desktop hash-based STARK provers (targeting under 5 seconds on a phone), public stateless fee relayers, and independent client verification &mdash; then retire the interactive CoinShuffle ballot server for good.</li>
</ol>

<blockquote>
  <p>A ballot box on Mars shouldn't break because a dust storm knocked out a radio link, and a secret vote cast today shouldn't become public when tomorrow's computers get smarter. Hash-based STARKs let a citizen prove their voice counts from anywhere on the planet, using nothing more fragile than SHA-256.</p>
</blockquote>

</article>

<!-- CONTINUE READING -->
<div class="continue-reading">
  <h3>Continue Learning</h3>
  <a href="/academy/post-quantum-marscoin" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-shield-halved" style="margin-right:8px; color:var(--mr-cyan);"></i> Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger</span>
    <span class="continue-card-arrow"><i class="fa-solid fa-chevron-right"></i></span>
  </a>
  <a href="/academy/coinshuffle-secret-ballots" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-shuffle" style="margin-right:8px; color:var(--mr-mars);"></i> CoinShuffle: Secret Ballots on a Public Blockchain</span>
    <span class="continue-card-arrow"><i class="fa-solid fa-chevron-right"></i></span>
  </a>
  <a href="/academy/op-return-blockchain-notarization" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-stamp" style="margin-right:8px; color:var(--mr-green);"></i> OP_RETURN: How the Martian Republic Writes History Into the Blockchain</span>
    <span class="continue-card-arrow"><i class="fa-solid fa-chevron-right"></i></span>
  </a>
  <a href="/academy" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-arrow-left" style="margin-right:8px; color:var(--mr-cyan);"></i> Back to The Academy</span>
    <span class="continue-card-arrow"><i class="fa-solid fa-chevron-right"></i></span>
  </a>
</div>

<!-- FOOTER -->
<footer class="mr-footer">
  <div class="mr-footer-inner">
    <div class="mr-footer-copy">
      &copy; 2014&ndash;{{ date('Y') }} The Marscoin Foundation, Inc.
    </div>
    <div class="mr-footer-links">
      <a href="/">Home</a>
      <a href="/academy">Academy</a>
      <a href="/congress/all">Congress</a>
      <a href="/privacy">Privacy</a>
    </div>
  </div>
</footer>

<script>
// Reading progress bar
window.addEventListener('scroll', function() {
  const article = document.querySelector('.article-content');
  if (!article) return;
  const rect = article.getBoundingClientRect();
  const articleTop = rect.top + window.scrollY;
  const articleHeight = article.offsetHeight;
  const scrolled = window.scrollY - articleTop + window.innerHeight * 0.3;
  const progress = Math.min(Math.max(scrolled / articleHeight * 100, 0), 100);
  document.getElementById('progress-bar').style.width = progress + '%';
});
</script>

</body>
</html>
