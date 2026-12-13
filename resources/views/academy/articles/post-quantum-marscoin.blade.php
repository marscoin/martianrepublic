<!DOCTYPE html>
<html lang="en">
<head>
<title>Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger - The Academy</title>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="How Marscoin Core v29.0 brings NIST FIPS 205 hash-based post-quantum signatures (SLH-DSA), mars1z addresses, hash-only HD wallets, and Emergency Rescue indexing to mainnet at block 3,642,000.">
<meta name="keywords" content="post-quantum cryptography, Marscoin v29, SLH-DSA, SPHINCS+, FIPS 205, mars1z, P2WPQH, Shor algorithm, Grover algorithm, quantum resistance, Martian Republic, blockchain security">
<meta property="og:title" content="Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger">
<meta property="og:description" content="Why Marscoin chose stateless SHA-256 signatures (NIST FIPS 205) over lattice schemes, how mars1z addresses and hash-only HD wallets work, and why Stage 1 activates as a soft fork at block 3,642,000.">
<meta property="og:image" content="https://martianrepublic.org/assets/academy/post-quantum-marscoin.jpg">
<meta property="og:type" content="article">
<meta property="og:url" content="https://martianrepublic.org/academy/post-quantum-marscoin">
<meta property="og:site_name" content="The Martian Republic">
<meta property="og:locale" content="en_US">
<meta property="article:published_time" content="2026-12-13">
<meta property="article:author" content="The Martian Republic">
<meta name="robots" content="index, follow">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger">
<meta name="twitter:description" content="Why Marscoin chose stateless SHA-256 signatures (NIST FIPS 205) over lattice schemes, how mars1z addresses and hash-only HD wallets work, and why Stage 1 activates as a soft fork at block 3,642,000.">
<meta name="twitter:image" content="https://martianrepublic.org/assets/academy/post-quantum-marscoin.jpg">
<link rel="icon" type="image/png" href="https://martianrepublic.org/assets/favicon.ico">
<link rel="canonical" href="https://martianrepublic.org/academy/post-quantum-marscoin">
@verbatim
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "Article",
  "headline": "Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger",
  "description": "How Marscoin Core v29.0 brings NIST FIPS 205 hash-based post-quantum signatures (SLH-DSA), mars1z addresses, hash-only HD wallets, and Emergency Rescue indexing to mainnet at block 3,642,000.",
  "image": "https://martianrepublic.org/assets/academy/post-quantum-marscoin.jpg",
  "datePublished": "2026-12-13",
  "author": { "@type": "Organization", "name": "The Martian Republic" },
  "publisher": {
    "@type": "Organization",
    "name": "The Martian Republic",
    "url": "https://martianrepublic.org",
    "logo": { "@type": "ImageObject", "url": "https://martianrepublic.org/assets/favicon.ico" }
  },
  "mainEntityOfPage": "https://martianrepublic.org/academy/post-quantum-marscoin"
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
  font-size: 26px;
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
    <a href="/">Home</a><span>/</span><a href="/academy">Academy</a><span>/</span><a href="/academy">Blockchain &amp; Marscoin</a><span>/</span><span style="color:var(--mr-text);">Post-Quantum Marscoin</span>
  </div>
  <span class="article-tag-hero">Blockchain &amp; Cryptography</span>
  <h1>Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger</h1>
  <div class="article-hero-meta">
    <span><i class="fa-solid fa-clock"></i> 16 min read</span>
    <span><i class="fa-solid fa-calendar"></i> December 2026</span>
    <span><i class="fa-solid fa-signal"></i> Technical</span>
    <span><i class="fa-solid fa-shield-halved"></i> Marscoin Core v29.0</span>
  </div>
</header>

<!-- FULL-BLEED HERO IMAGE -->
<div class="article-hero-image">
  <img src="/assets/academy/post-quantum-marscoin.jpg" alt="A dark Martian cryptographic vault overlooking Valles Marineris, with cyan geometric hash-tree shields protecting rust-red blockchain streams">
</div>

<!-- ARTICLE BODY -->
<article class="article-content">

<p>Everything in the Martian Republic leans on one simple rule: only the person who holds a private key can sign a Marscoin transaction. Your coins, your civic ID, your ballots in Congress, and your Logbook timestamps all depend on those signatures holding up for decades, long past the day a real settlement starts using them on Mars.</p>

<p><strong>Marscoin Core v29.0</strong> activates on mainnet at block <strong>3,642,000</strong>, which should arrive around <strong>January 11, 2027 UTC</strong>. It adds quantum-safe signatures to the chain as a backward-compatible soft fork. New <code>mars1z&hellip;</code> addresses drop elliptic-curve math in favor of <strong>SLH-DSA-SHA2-128s</strong> (NIST <strong>FIPS 205</strong>), a signature scheme built out of <strong>SHA-256</strong> hashes and nothing else.</p>

<p>Below we break down what quantum computers can and can't break, why hash-based signatures fit a century-long ledger better than lattice schemes, how <code>mars1z&hellip;</code> addresses and the emergency backup system work inside the code, and what citizens should do next.</p>

<div class="stat-grid">
  <div class="stat-box cyan">
    <div class="stat-num">3,642,000</div>
    <div class="stat-label">Mainnet Activation Block (~Jan 11, 2027)</div>
  </div>
  <div class="stat-box mars">
    <div class="stat-num">FIPS 205</div>
    <div class="stat-label">SLH-DSA-SHA2-128s (Pure SHA-256)</div>
  </div>
  <div class="stat-box green">
    <div class="stat-num">Soft Fork</div>
    <div class="stat-label">Zero Cutoff &bull; Legacy Keys Stay Valid</div>
  </div>
</div>

<h2>1. Shor vs. Grover: What Quantum Computers Actually Break</h2>

<p>News stories about quantum computing tend to lump all cryptography together, which makes the threat sound scarier and fuzzier than it is. A blockchain uses two very different kinds of math: <strong>digital signatures</strong> and <strong>hash functions</strong>. Quantum physics hits them in completely different ways.</p>

<p>As we covered in <a href="/academy/public-key-cryptography">Public-Key Cryptography: The Mathematics of Trust</a>, older Marscoin transactions use <strong>ECDSA</strong> on the <code>secp256k1</code> elliptic curve. The lock relies on one hard problem: if you know a public point <code>Q = d &middot; G</code>, you can't work backward on a normal computer to find the secret number <code>d</code>. In 1994, Peter Shor showed that a large, error-corrected quantum computer can solve that exact problem fast. Given an exposed public key, it could recover the private key in minutes or hours instead of billions of years.</p>

<p>Hash functions like <strong>SHA-256</strong> don't have that kind of algebraic shortcut. The strongest known quantum attack on a plain hash function is <strong>Grover's algorithm</strong>, and it only gives a square-root speedup. Reversing a 256-bit hash still takes on the order of <code>2<sup>128</sup></code> sequential quantum steps, which stays well out of reach even for mature quantum machines.</p>

<div class="callout">
  <p><strong>The core split:</strong> Elliptic curves (<code>secp256k1</code>) collapse once a large quantum computer sees your public key. SHA-256 takes a square-root haircut under Grover's algorithm and still stays safe.</p>
</div>

<p>That split also tells us which existing coins are most exposed. A normal <code>M&hellip;</code> address (<code>P2PKH</code>) or SegWit <code>mars1q&hellip;</code> address (<code>P2WPKH</code>) does not put your public key on the blockchain when someone pays you; it only records a hash of that key. As long as you never spend from that address, an attacker has nothing to feed into Shor's algorithm. The moment you spend, though, your wallet has to publish the raw public key so nodes can check your signature. If you keep reusing that address afterward, or if you still hold early <code>P2PK</code> coins where the public key sat in the open from day one, that key is visible on the chain forever.</p>

<h2>2. What Our December 2026 Chain Census Found</h2>

<p>Instead of guessing how many coins sit on exposed keys, the Marscoin Foundation scanned the live UTXO set and all blocks up to height <strong>3,618,648</strong> (December 8, 2026). At that block, the chain held 456,670 unspent outputs worth 39,498,166.23 MARS across 3,967,179 historical transactions.</p>

<table class="compare-table">
<thead>
<tr>
  <th>UTXO Exposure Class</th>
  <th>Coins (UTXOs)</th>
  <th>Balance (MARS)</th>
  <th>Share of Supply</th>
  <th>Quantum Posture</th>
</tr>
</thead>
<tbody>
<tr>
  <td class="system-name">Exposed at Rest (<code>P2PK</code>)</td>
  <td class="mono">22,221</td>
  <td class="mono">887,459.50</td>
  <td class="mono">2.25%</td>
  <td>Raw pubkey sits directly in scriptPubKey</td>
</tr>
<tr>
  <td class="system-name">Exposed by Reuse (<code>P2PKH</code>)</td>
  <td class="mono">236,672</td>
  <td class="mono">17,316,663.70</td>
  <td class="mono">43.84%</td>
  <td>Pubkey revealed by an earlier spend</td>
</tr>
<tr class="mr-highlight">
  <td class="system-name">Hashed / Unrevealed (<code>P2PKH</code>, <code>P2SH</code>, <code>SegWit v0</code>)</td>
  <td class="mono">197,777</td>
  <td class="mono">21,294,043.02</td>
  <td class="mono">53.91%</td>
  <td>Pubkey hidden behind hash until spent</td>
</tr>
</tbody>
</table>

<p>The numbers are blunt: <strong>46.09% of all Marscoin</strong> sits on exposed public keys, and almost all of it came from reusing old addresses rather than early <code>P2PK</code> mining. Good habits already matter today. In the Martian Republic, keeping a low-balance <strong>civic address</strong> for public votes and endorsements separate from your <strong>savings wallet</strong> means participating in governance never exposes your main balance.</p>

<p>Still, good habits only take you halfway. The second you spend even a fresh legacy address, its public key sits in the mempool while waiting for a block. Real protection requires a signature scheme that stays unforgeable even when your public key is printed in plain sight.</p>

<h2>3. Why SLH-DSA (NIST FIPS 205) Fits Marscoin Best</h2>

<p>From 2016 to 2024, NIST ran an open worldwide contest to standardize post-quantum signatures. Three families came out of it: <strong>lattice schemes</strong> (ML-DSA / Dilithium and FN-DSA / Falcon), <strong>stateful hash trees</strong> (XMSS and LMS), and <strong>stateless hash signatures</strong> (<strong>SLH-DSA</strong>, formerly SPHINCS+, published as <strong>FIPS 205</strong>).</p>

<p>A website certificate expires in ninety days, so small lattice signatures make plenty of sense on the web. A planetary ledger has to protect money and civic records across a hundred years, where a surprise mathematical break would be catastrophic.</p>

<table class="compare-table">
<thead>
<tr>
  <th>Signature Scheme</th>
  <th>Security Basis</th>
  <th>Stateless?</th>
  <th>Pubkey</th>
  <th>Signature</th>
  <th>Fit for Marscoin</th>
</tr>
</thead>
<tbody>
<tr>
  <td class="system-name">ECDSA (<code>secp256k1</code>)</td>
  <td>Elliptic curve DLP</td>
  <td class="mono">Yes</td>
  <td class="mono">33 B</td>
  <td class="mono">~72 B</td>
  <td>Legacy baseline; broken by Shor's algorithm</td>
</tr>
<tr>
  <td class="system-name">ML-DSA (Dilithium, FIPS 204)</td>
  <td>Module-LWE / Module-SIS lattices</td>
  <td class="mono">Yes</td>
  <td class="mono">1,312 B</td>
  <td class="mono">2,420 B</td>
  <td>Compact, but depends on newer lattice math</td>
</tr>
<tr>
  <td class="system-name">FN-DSA (Falcon, draft FIPS 206)</td>
  <td>NTRU lattices</td>
  <td class="mono">Yes</td>
  <td class="mono">897 B</td>
  <td class="mono">~666 B</td>
  <td>Smallest PQ sig, but tricky floating-point signing</td>
</tr>
<tr>
  <td class="system-name">XMSS / LMS</td>
  <td>Hash functions only</td>
  <td class="mono" style="color:var(--mr-red);">No (stateful)</td>
  <td class="mono">~64 B</td>
  <td class="mono">~2.5 KB</td>
  <td>Restoring an old backup can wreck the private key</td>
</tr>
<tr class="mr-highlight">
  <td class="system-name" style="color:var(--mr-cyan);">SLH-DSA-SHA2-128s (FIPS 205)</td>
  <td><strong>SHA-256 only</strong></td>
  <td class="mono" style="color:var(--mr-green);"><strong>Yes</strong></td>
  <td class="mono"><strong>32 B</strong></td>
  <td class="mono"><strong>7,857 B</strong></td>
  <td><strong>Chosen for v29.0 &mdash; minimal assumptions, backup-safe</strong></td>
</tr>
</tbody>
</table>

<p>Marscoin Core <code>v29.0</code> locks post-quantum consensus to hash-based signatures only, for three practical reasons:</p>

<ul>
  <li><strong>No new math to gamble on.</strong> Lattice schemes have held up well so far, yet several rival NIST finalists from algebraic families (including Rainbow and SIKE) fell to classical attacks right in the middle of the contest. SLH-DSA has no algebraic trapdoor at all. Its security reduces directly to <strong>SHA-256</strong>, the same hash function that has guarded Bitcoin and Marscoin blocks for over a decade.</li>
  <li><strong>Normal backups work safely.</strong> Stateful hash trees like XMSS require a wallet to remember which one-time leaf it used last. Restore a week-old backup, sign once with a repeated leaf, and an attacker can forge transactions from that key. SLH-DSA stacks Merkle trees and few-time FORS signatures so each spend stands on its own. Your paper seed phrase and encrypted <code>wallet.dat</code> are safe to restore.</li>
  <li><strong>Built into every binary with zero outside crypto packages.</strong> Every <code>v29.0</code> node compiles fourteen pinned C files from <code>slhdsa-c</code> directly into the daemon, and CI checks each file against upstream SHA-256 digests. There is no optional library switch, so two nodes can never split over a mismatch in system crypto packages.</li>
</ul>

<div class="callout green">
  <p><strong>What it costs in bytes:</strong> An SLH-DSA-SHA2-128s signature is <strong>7,856 bytes</strong> (7,857 bytes with Marscoin's 1-byte version tag), roughly 100 times larger than an ECDSA signature. Because SegWit counts witness data at one-quarter weight, a typical single-input <code>mars1z&hellip;</code> spend uses about 2,100 virtual bytes. With 123-second blocks and 4,000,000 weight units of room, mainnet can confirm hundreds of quantum-safe spends per block without a hard fork.</p>
</div>

<h2>4. Inside <code>mars1z&hellip;</code> Outputs and Hash-Only HD Wallets</h2>

<p>Picking a strong signature scheme is only half the job. Addresses, transaction hashing, and key derivation all have to match, or elliptic curves sneak back in through the side door.</p>

<div class="protocol-flow">
  <div class="flow-title">Marscoin v29.0 Post-Quantum Stack (Zero Elliptic Curves End-to-End)</div>
  <div class="flow-stack">
    <div class="flow-layer">
      <span class="flow-label">Wallet Tree</span>
      <span class="flow-component">wpq() Hash-Only HD (SLIP-44 107')</span>
      <span class="flow-protocol">HMAC-SHA512 + HKDF-Expand-SHA512</span>
    </div>
    <div class="flow-arrow">&darr; derives deterministic 48-byte SLH-DSA keygen seeds (SK.seed || SK.prf || PK.seed)</div>
    <div class="flow-layer">
      <span class="flow-label">Keypair</span>
      <span class="flow-component">SLH-DSA-SHA2-128s (param_set_id = 0x01)</span>
      <span class="flow-protocol">32 B public key / 64 B secret key</span>
    </div>
    <div class="flow-arrow">&darr; commits program = SHA256(0x01 || pubkey)</div>
    <div class="flow-layer">
      <span class="flow-label">Output Script</span>
      <span class="flow-component">OP_2 &lt;32-byte program&gt; (P2WPQH)</span>
      <span class="flow-protocol">BIP-350 Bech32m &rarr; mars1z&hellip;</span>
    </div>
    <div class="flow-arrow">&darr; spends with 3-item witness stack &amp; domain-separated SignatureHashPQ</div>
    <div class="flow-layer">
      <span class="flow-label">Verification</span>
      <span class="flow-component">Pure FIPS 205 Verify(msg=sighash, ctx="marscoin-p2wpqh-v1")</span>
      <span class="flow-protocol">SHA-256 hypertree proof (~1 ms verify)</span>
    </div>
  </div>
</div>

<div class="step-card">
  <div class="step-number">01</div>
  <h4>Witness Version 2 (<code>P2WPQH</code>) and Room to Upgrade Later</h4>
  <p>A quantum-safe address uses SegWit witness version 2 encoded in BIP-350 Bech32m. In Bech32m, version 2 maps to the letter <code>z</code> right after the separator, which gives <code>mars1z&hellip;</code> on mainnet and <code>mqt1z&hellip;</code> on the <code>marsqnet</code> test network. On-chain, the output is just <code>OP_2</code> followed by a 32-byte hash of the version tag and public key: <code>SHA256(param_set_id || public_key)</code>.</p>
  <div class="step-detail">scriptPubKey: 0x52 0x20 &lt;SHA256(0x01 || 32-byte SLH-DSA pubkey)&gt;</div>
</div>

<p>Packing the 1-byte parameter ID inside that 32-byte hash gives two advantages. Your public key stays hidden until you spend, and Marscoin can add stronger hash-based parameter sets (such as 192-bit or 256-bit SLH-DSA) later on without changing the <code>mars1z&hellip;</code> address format.</p>

<div class="step-card mars">
  <div class="step-number">02</div>
  <h4>Three-Item Witness Stack and <code>SignatureHashPQ</code></h4>
  <p>To spend a <code>mars1z&hellip;</code> coin, the wallet supplies three items in the witness: the signature payload (<code>0x01</code> plus the 7,856-byte signature and an optional non-zero sighash byte), the 1-byte parameter ID, and the 32-byte public key. A node checks the cheap SHA-256 commitment first. Only if that matches does it verify the SLH-DSA signature over <code>SignatureHashPQ</code>, a fresh digest format that commits to all input amounts and scripts and drops old Bitcoin quirks like the out-of-range <code>SIGHASH_SINGLE</code> bug.</p>
  <div class="step-detail">Witness Stack: [ 0x01 || sig_bytes (7856 B) || optional_sighash ] [ 0x01 ] [ pubkey (32 B) ]</div>
</div>

<div class="step-card green">
  <div class="step-number">03</div>
  <h4>Pure-Hash HD Wallets (<code>wpq()</code>, SLIP-44 <code>107'</code>)</h4>
  <p>Standard HD wallets derive child keys with BIP-32 elliptic-curve math. If a post-quantum wallet kept BIP-32 underneath, elliptic curves would still sit inside its key tree. Marscoin <code>v29.0</code> builds a separate <strong>hash-only HD tree</strong> out of <code>HMAC-SHA512</code> and <code>HKDF-Expand-SHA512</code> using hardened paths under SLIP-44 coin type <code>107'</code>. Wallets store these accounts as <code>wpq(mpqprv1&hellip;)</code> descriptors, so elliptic-curve math is gone from the entire chain of custody between your seed and your signature.</p>
  <div class="step-detail">Path: m / 107' / account' / branch' / index' &rarr; 48-byte SLH-DSA seed (pure HMAC/HKDF-SHA512)</div>
</div>

<h2>5. The Emergency Backup Plan (<code>MRC v1</code> and <code>MRR v1</code>)</h2>

<p>Once block <code>3,642,000</code> passes, active holders can move right to <code>mars1z&hellip;</code> with a normal transaction. Good engineering also plans for the worst-case surprise: what if coins sit idle in deep cold storage for years, and quantum hardware matures far faster than scientists expect?</p>

<p>Marscoin's <strong>Emergency Rescue</strong> system works like a <strong>sealed notary envelope paired with a fire extinguisher behind glass</strong>. Starting at block <code>3,642,000</code>, nodes index optional rescue commitments (<code>MRC v1</code>) on-chain, while the actual emergency spend switch stays locked shut.</p>

<ol>
  <li><strong>Sealing the receipt (<code>MRC v1</code>):</strong> While your legacy keys are still safe, you can post a 103-byte <code>OP_RETURN</code> record holding three 32-byte hashes: an Account ID (<code>AID</code>), a Secret-to-Destination Proof (<code>SDP</code>), and a Merkle root (<code>R</code>) covering pre-built sweep transactions that pay your <code>mars1z&hellip;</code> address. Each receipt burns at least <code>0.01 MARS</code> so spammers can't flood the chain, and nothing secret is exposed.</li>
  <li><strong>Tracking active receipts:</strong> Full nodes keep a reorg-safe LevelDB index (<code>rescue/</code>) of these commitments from block <code>3,642,000</code> onward, with a maturity wait of <code>D = 720</code> blocks (about one Martian sol) and an expiry window of <code>E = 63,000</code> blocks.</li>
  <li><strong>Locked shut by default (<code>H_bg = 0</code>):</strong> The break-glass reveal spend (<code>MRR v1</code>) &mdash; which would let a committed owner sweep old coins by proving knowledge of their pre-quantum derivation secret without an ECDSA signature &mdash; is turned off (<code>nBreakGlassHeight = 0</code>) in all standard releases. It can never move a coin unless a real quantum emergency hits and the community explicitly ships an activation height to break the glass.</li>
</ol>

<div class="callout amber">
  <p><strong>A spare parachute for cold storage:</strong> Most people won't ever need Emergency Rescue because sending coins directly to <code>mars1z&hellip;</code> after block <code>3,642,000</code> is simpler. The commitment index is built in now so that if a crisis ever arrives, the escape hatch is already audited and recorded in the ledger's history.</p>
</div>

<h2>6. Why Two Stages Beat a Rushed Hard Fork</h2>

<p>If you've read <a href="/academy/scrypt-vs-randomx">Scrypt vs RandomX: The Mining Algorithm Debate for Mars</a>, you know Marscoin also plans for CPU-friendly RandomX mining and Adaptive Block Weight Limits (ABWL) when a Martian colony has to mine on general-purpose computers. Both RandomX v2 and ABWL are already written and running live on our <code>marsqnet</code> test network.</p>

<p>Why did <code>v29.0</code> leave mainnet on merged-mined Scrypt and ship post-quantum cryptography first as a <strong>Stage 1 soft fork</strong>?</p>

<ul>
  <li><strong>No disruption to exchanges, pools, or holders.</strong> A soft fork turns on <code>mars1z&hellip;</code> rules at block <code>3,642,000</code> while staying compatible with merged-mined Scrypt blocks and every existing <code>M&hellip;</code> and <code>mars1q&hellip;</code> address.</li>
  <li><strong>Borrowed Scrypt security stays in place.</strong> While Marscoin is still operating from Earth, merged mining with Litecoin and Dogecoin protects transactions, ballots, and citizenship records at almost zero extra cost.</li>
  <li><strong>Cryptography shouldn't wait on hard-fork politics.</strong> Changing mining algorithms or dynamic block sizes deserves patient public debate in Congress and across the community. Quantum protection doesn't need to wait for that debate to finish.</li>
</ul>

<p>Stage 1 (<code>v29.0</code>) also turns on <code>BIP34</code> block-height tags in coinbase transactions at height <code>3,642,000</code> and replaces legacy floating-point math in old DarkGravityWave v2 blocks (<code>120,000&ndash;125,998</code>) with exact integer math that produces identical results on Linux x86-64 and Apple Silicon ARM64. Stage 2 features remain live on <code>marsqnet</code> for testing until the community decides whether and when to adopt them.</p>

<h2>7. What Citizens Should Do Next</h2>

<p>Nobody needs to panic or pause activity in the Martian Republic. The rollout follows three simple steps:</p>

<ol>
  <li><strong>Before block <code>3,642,000</code>:</strong> Keep savings separate from your active civic address, and stop reusing legacy addresses for new deposits. Don't try to send coins to a <code>mars1z&hellip;</code> address before activation; updated wallets block pre-activation <code>mars1z&hellip;</code> sends automatically so coins can't land in an unactivated output.</li>
  <li><strong>Before January 11, 2027 (Node Operators, Pools, Exchanges):</strong> Update <code>marscoind</code> to <strong>Marscoin Core v29.0</strong> from the <a href="https://github.com/marscoin/marscoin/tree/29.x" target="_blank" rel="noopener"><code>29.x</code> branch</a>. Existing Scrypt AuxPoW calls and legacy address tools keep working without changes.</li>
  <li><strong>After block <code>3,642,000</code> activates:</strong> Update Marscoin Core Qt, Electrum-Mars, or the Martian Republic mobile app (MarsWallet). Check your seed backup, then use the built-in migration tool to sweep legacy savings into <code>mars1z&hellip;</code> addresses at your own pace while leaving your civic reserve intact.</li>
</ol>

<blockquote>
  <p>A settlement on Mars can't wait for a crisis to swap the locks on its vault. Grounding Marscoin's signatures in plain SHA-256 years before quantum machines arrive turns a looming risk into routine maintenance.</p>
</blockquote>

</article>

<!-- CONTINUE READING -->
<div class="continue-reading">
  <h3>Continue Learning</h3>
  <a href="/academy/stark-secret-ballots" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-user-secret" style="margin-right:8px; color:var(--mr-mars);"></i> STARK Secret Ballots: Offline, Quantum-Safe Voting for a Martian Republic</span>
    <span class="continue-card-arrow"><i class="fa-solid fa-chevron-right"></i></span>
  </a>
  <a href="/academy/public-key-cryptography" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-key" style="margin-right:8px; color:var(--mr-cyan);"></i> Public-Key Cryptography: The Mathematics of Trust</span>
    <span class="continue-card-arrow"><i class="fa-solid fa-chevron-right"></i></span>
  </a>
  <a href="/academy/hd-wallets-and-civic-identity" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-wallet" style="margin-right:8px; color:var(--mr-green);"></i> HD Wallets &amp; Civic Identity: Your Key to Mars</span>
    <span class="continue-card-arrow"><i class="fa-solid fa-chevron-right"></i></span>
  </a>
  <a href="/academy/scrypt-vs-randomx" class="continue-card">
    <span class="continue-card-title"><i class="fa-solid fa-microchip" style="margin-right:8px; color:var(--mr-amber);"></i> Scrypt vs RandomX: The Mining Algorithm Debate for Mars</span>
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
