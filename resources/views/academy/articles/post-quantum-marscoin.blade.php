<!DOCTYPE html>
<html lang="en">
<head>
<title>Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger - The Academy</title>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="How Marscoin Core v29.0 brings NIST FIPS 205 hash-based post-quantum signatures (SLH-DSA), mars1z addresses, hash-only HD wallets, and Emergency Rescue indexing to mainnet at block 3,642,000.">
<meta name="keywords" content="post-quantum cryptography, Marscoin v29, SLH-DSA, SPHINCS+, FIPS 205, mars1z, P2WPQH, Shor algorithm, Grover algorithm, quantum resistance, Martian Republic, blockchain security">
<meta property="og:title" content="Post-Quantum Marscoin: How SHA-256 Signatures Future-Proof a Multi-Planetary Ledger">
<meta property="og:description" content="Why Marscoin chose stateless SHA-256 signatures (NIST FIPS 205) over lattice schemes, how mars1z addresses and hash-only HD wallets work, and why Stage 1 activates as a pure soft fork at block 3,642,000.">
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
<meta name="twitter:description" content="Why Marscoin chose stateless SHA-256 signatures (NIST FIPS 205) over lattice schemes, how mars1z addresses and hash-only HD wallets work, and why Stage 1 activates as a pure soft fork at block 3,642,000.">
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
    <span><i class="fa-solid fa-clock"></i> 18 min read</span>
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

<p>Every institution in the Martian Republic rests on a single foundation: the assumption that only the holder of a private key can sign a transaction on the Marscoin blockchain. Your savings, your civic identity, your congressional ballots, and your timestamped Logbook discoveries all depend on digital signatures remaining unforgeable &mdash; not just this year, but decades from now when a real Martian settlement depends on them.</p>

<p>In <strong>Marscoin Core v29.0</strong> (activating on mainnet at buried block height <strong>3,642,000</strong>, projected for <strong>January 11, 2027 UTC</strong>), Marscoin takes a decisive architectural step: adding native, consensus-enforced <strong>post-quantum digital signatures</strong> directly into the protocol as a backward-compatible soft fork. New <code>mars1z&hellip;</code> addresses replace elliptic-curve math with <strong>NIST FIPS 205 SLH-DSA-SHA2-128s</strong> &mdash; a stateless signature scheme whose security rests solely on <strong>SHA-256</strong>.</p>

<p>This essay explains the threat without hype, walks through why hash-based signatures outperform every post-quantum alternative for a long-horizon ledger, unpacks how <code>mars1z&hellip;</code> outputs, pure-hash HD wallets, and Emergency Rescue commitments work under the hood, and shows how citizens should prepare.</p>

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

<p>Popular commentary often blurs two completely different parts of blockchain cryptography: <strong>digital signatures</strong> and <strong>cryptographic hashes</strong>. Understanding the difference explains why Marscoin's upgrade works the way it does.</p>

<p>As explored in <a href="/academy/public-key-cryptography">Public-Key Cryptography: The Mathematics of Trust</a>, legacy Marscoin transactions use <strong>ECDSA over the <code>secp256k1</code> elliptic curve</strong>. Its security depends on the <em>elliptic-curve discrete logarithm problem</em>: given a public key point <code>Q = d &middot; G</code>, no classical computer can recover the private scalar <code>d</code>. In 1994, mathematician Peter Shor proved that a sufficiently large, fault-tolerant quantum computer can solve that problem in polynomial time &mdash; turning a calculation that would outlive the universe into one measured in minutes or hours.</p>

<p>Cryptographic hash functions like <strong>SHA-256</strong> behave completely differently. They have no algebraic group structure for Shor's algorithm to exploit. The best known quantum attack against an unstructured hash function is <strong>Grover's algorithm</strong>, which offers at most a <em>quadratic</em> speedup. Finding a preimage for a 256-bit hash still requires roughly <code>2<sup>128</sup></code> sequential quantum operations &mdash; far beyond physical feasibility even for mature quantum hardware.</p>

<div class="callout">
  <p><strong>The core asymmetry of quantum cryptography:</strong> Elliptic curves (<code>secp256k1</code>) break exponentially under Shor's algorithm whenever a public key is known. SHA-256 loses at most half its bit-length under Grover's algorithm, leaving 256-bit digests firmly in the realm of unbreakable physics.</p>
</div>

<p>That asymmetry immediately answers a second question: <em>are existing Marscoin addresses already exposed?</em> Not all of them equally. On a Bitcoin-derived chain, a legacy <code>P2PKH</code> address (<code>M&hellip;</code>) or native SegWit <code>P2WPKH</code> address (<code>mars1q&hellip;</code>) actually publishes a <em>hash</em> of the public key, not the public key itself. Until you spend from that address, an attacker looking at the ledger sees only the hash. The moment you spend from it, however, your spending transaction places the raw public key permanently on the blockchain. If you ever receive new coins at that same address afterward &mdash; or if you hold very old <code>P2PK</code> outputs where the public key sat directly in the locking script &mdash; that public key is exposed at rest forever.</p>

<h2>2. What Our December 2026 Chain Census Revealed</h2>

<p>Rather than guessing about exposure, the Marscoin Foundation audited the entire live UTXO set and every single historical block up to height <strong>3,618,648</strong> (December 8, 2026 &mdash; 456,670 unspent outputs totaling 39,498,166.23 MARS across 3,967,179 transactions).</p>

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

<p>The headline finding is unambiguous: <strong>46.09% of all Marscoin</strong> sits on exposed public keys, and almost all of that exposure comes from address reuse &mdash; not early <code>P2PK</code> blocks. Even before post-quantum outputs activate, good wallet hygiene cuts exposure dramatically. In the Martian Republic specifically, separating a citizen's low-balance <strong>civic identity address</strong> (which intentionally signs repeated governance actions) from their <strong>savings treasury</strong> ensures that public participation never leaves large balances sitting behind a revealed elliptic-curve key.</p>

<p>But hygiene alone is not a complete defense. The instant you broadcast a spend from even an unrevealed legacy address, its public key enters the mempool while waiting for confirmation. True quantum safety requires signatures that remain unforgeable <em>even when the public key is wide open in plain sight</em>.</p>

<h2>3. Why SLH-DSA (NIST FIPS 205) Beats Every Alternative</h2>

<p>Between 2016 and 2024, the U.S. National Institute of Standards and Technology (NIST) ran a multi-year global cryptographic competition to standardize post-quantum digital signatures. Three distinct families emerged: <strong>lattice-based schemes</strong> (ML-DSA / Dilithium and FN-DSA / Falcon), <strong>stateful hash-based trees</strong> (XMSS and LMS), and <strong>stateless hash-based signatures</strong> (<strong>SLH-DSA</strong>, formerly SPHINCS+, standardized as <strong>FIPS 205</strong>).</p>

<p>For a general-purpose website TLS certificate that expires in 90 days, small lattice signatures are a great fit. For a sovereign blockchain ledger intended to secure wealth and constitutional records across a century &mdash; potentially across two planets &mdash; the engineering priorities are very different.</p>

<table class="compare-table">
<thead>
<tr>
  <th>Signature Scheme</th>
  <th>Hardness Assumption</th>
  <th>Stateless?</th>
  <th>Pubkey</th>
  <th>Signature</th>
  <th>Verdict for Marscoin</th>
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
  <td>Compact, but introduces structured lattice assumptions</td>
</tr>
<tr>
  <td class="system-name">FN-DSA (Falcon, draft FIPS 206)</td>
  <td>NTRU lattices</td>
  <td class="mono">Yes</td>
  <td class="mono">897 B</td>
  <td class="mono">~666 B</td>
  <td>Smallest PQ sig, but delicate floating-point signing</td>
</tr>
<tr>
  <td class="system-name">XMSS / LMS</td>
  <td>Hash functions only</td>
  <td class="mono" style="color:var(--mr-red);">No (stateful)</td>
  <td class="mono">~64 B</td>
  <td class="mono">~2.5 KB</td>
  <td>Catastrophic key loss if an old wallet backup is restored</td>
</tr>
<tr class="mr-highlight">
  <td class="system-name" style="color:var(--mr-cyan);">SLH-DSA-SHA2-128s (FIPS 205)</td>
  <td><strong>SHA-256 only</strong></td>
  <td class="mono" style="color:var(--mr-green);"><strong>Yes</strong></td>
  <td class="mono"><strong>32 B</strong></td>
  <td class="mono"><strong>7,857 B</strong></td>
  <td><strong>Selected for Marscoin v29.0 &mdash; minimal assumptions, backup-safe</strong></td>
</tr>
</tbody>
</table>

<p>Marscoin Core <code>v29.0</code> enforces an explicit consensus policy: <strong>post-quantum consensus signatures are restricted exclusively to hash-based schemes</strong>. Three concrete advantages drove that decision:</p>

<ul>
  <li><strong>Zero new mathematical bets.</strong> Structured lattice cryptography has survived serious scrutiny, but several high-profile NIST candidates from alternative families (such as Rainbow and SIKE) fell to classical mathematical attacks during the competition itself. SLH-DSA introduces <em>no</em> algebraic trapdoor whatsoever. Its security reduces mathematically to the preimage and collision resistance of <strong>SHA-256</strong> &mdash; a primitive already battle-tested for decades and already trusted to chain every block in the ledger.</li>
  <li><strong>Completely stateless backups.</strong> Stateful hash-based schemes (XMSS/LMS) track a one-time signature counter. If a citizen restores a wallet backup from a week ago and signs a new transaction with a previously used leaf index, an attacker can forge arbitrary signatures from that key. SLH-DSA uses a hypertree of Merkle trees and few-time FORS signatures so every spend is statistically independent &mdash; meaning a paper seed phrase or encrypted <code>wallet.dat</code> behaves safely just as users expect.</li>
  <li><strong>Unconditionally vendored, zero external crypto dependencies.</strong> Every Marscoin Core <code>v29.0</code> node compiles a pinned, 14-file pure-C implementation of <code>slhdsa-c</code> directly into the consensus binary, checked byte-for-byte against upstream SHA-256 digests in CI. There is no optional library toggle and no risk of two nodes disagreeing over a block because they linked different system crypto packages.</li>
</ul>

<div class="callout green">
  <p><strong>The trade-off, honestly stated:</strong> SLH-DSA-SHA2-128s signatures are <strong>7,856 bytes</strong> (7,857 bytes with Marscoin's 1-byte parameter-set header) &mdash; roughly 100&times; larger than a 72-byte ECDSA signature. Under SegWit's 4:1 witness discount, a typical single-input <code>mars1z&hellip;</code> spend weighs ~2,100 virtual bytes. On a chain producing 123-second blocks with 4,000,000 weight units of capacity, that comfortably supports hundreds of post-quantum transactions per block from day one &mdash; with zero hard fork required.</p>
</div>

<h2>4. Inside <code>mars1z&hellip;</code> Outputs and Hash-Only HD Wallets</h2>

<p>Choosing the signature algorithm is only half the engineering problem. How that signature plugs into addresses, transaction digests, and wallet key hierarchies determines whether the protocol stays clean for the next fifty years.</p>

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
  <h4>Witness Version 2 (<code>P2WPQH</code>) &amp; Algorithm Agility</h4>
  <p>A post-quantum output uses native SegWit witness version 2 encoded in BIP-350 Bech32m, which places the character <code>z</code> directly after the separator to create <code>mars1z&hellip;</code> addresses (and <code>mqt1z&hellip;</code> on the <code>marsqnet</code> test network). On-chain, the locking script is simply <code>OP_2 &lt;32-byte program&gt;</code>, where the program is <code>SHA256(param_set_id || public_key)</code>.</p>
  <div class="step-detail">scriptPubKey: 0x52 0x20 &lt;SHA256(0x01 || 32-byte SLH-DSA pubkey)&gt;</div>
</div>

<p>Hashing the 1-byte parameter-set ID right inside the 32-byte witness program achieves two quiet wins: the public key remains hidden at rest until spend time, and Marscoin can introduce stronger hash-based parameter sets (for example, 192-bit or 256-bit SLH-DSA variants) in future soft forks without ever needing a new address prefix.</p>

<div class="step-card mars">
  <div class="step-number">02</div>
  <h4>Clean Witness Framing &amp; <code>SignatureHashPQ</code></h4>
  <p>Spending a <code>mars1z&hellip;</code> output requires an exact three-item witness stack: the signature payload (<code>0x01 || 7,856-byte signature</code> plus an optional non-zero BIP-341 sighash flag), the 1-byte parameter-set ID, and the 32-byte public key. Nodes verify the hash commitment first (a single cheap SHA-256 check) before running SLH-DSA verification against a clean, domain-separated digest (<code>SignatureHashPQ</code>) that commits to all input amounts and scriptPubKeys and eliminates legacy quirks like Bitcoin's out-of-range <code>SIGHASH_SINGLE</code> bug.</p>
  <div class="step-detail">Witness Stack: [ 0x01 || sig_bytes (7856 B) || optional_sighash ] [ 0x01 ] [ pubkey (32 B) ]</div>
</div>

<div class="step-card green">
  <div class="step-number">03</div>
  <h4>Pure Hash-Based HD Derivation (<code>wpq()</code>, SLIP-44 <code>107'</code>)</h4>
  <p>A subtle trap in naive post-quantum wallet designs is deriving quantum keys from a standard BIP-32 elliptic-curve HD tree. Marscoin <code>v29.0</code> avoids that completely with a dedicated <strong>hash-only HD tree</strong> using <code>HMAC-SHA512</code> and <code>HKDF-Expand-SHA512</code> under hardened-only derivation paths on SLIP-44 coin type <code>107'</code> (Marscoin). Wallets describe these accounts with top-level <code>wpq(mpqprv1&hellip;)</code> descriptors &mdash; meaning not a single elliptic-curve operation exists anywhere between your wallet seed and your on-chain signature.</p>
  <div class="step-detail">Path: m / 107' / account' / branch' / index' &rarr; 48-byte SLH-DSA seed (pure HMAC/HKDF-SHA512)</div>
</div>

<h2>5. The Built-In Emergency Rescue Lifeboat (<code>MRC v1</code>)</h2>

<p>Activating <code>mars1z&hellip;</code> gives every active holder a quantum-safe vault. Yet responsible protocol design also asks the hardest tail-risk question: <em>what if quantum computing leaps ahead unexpectedly before everyone has migrated, or while coins sit in deep cold storage?</em></p>

<p>To prepare for that scenario without rushing a brittle emergency patch under pressure, <code>v29.0</code> activates consensus indexing for <strong>Emergency Rescue commitments (<code>MRC v1</code>)</strong> at the same height <code>3,642,000</code>.</p>

<p>The mechanism uses a classic <strong>commit-then-reveal</strong> proof structure:</p>

<ol>
  <li><strong>Pre-emptive Commitment (<code>MRC v1</code>):</strong> A holder who still controls a legacy wallet (or BIP-32 seed) can optionally publish a compact 103-byte <code>OP_RETURN</code> record carrying three 32-byte cryptographic commitments: an Account ID (<code>AID</code>), a Secret-to-Destination Proof (<code>SDP</code>), and a Merkle root (<code>R</code>) over pre-built rescue transactions paying a <code>mars1z&hellip;</code> address. Every commitment burns at least <code>0.01 MARS</code> to prevent chain spam. Nothing secret is revealed on-chain.</li>
  <li><strong>Deterministic Indexing:</strong> Full nodes maintain a compact, reorg-safe LevelDB index (<code>rescue/</code>) of all active <code>MRC v1</code> commitments from block <code>3,642,000</code> onward, enforcing maturity (<code>D = 720</code> blocks, ~1 sol) and expiry windows (<code>E = 63,000</code> blocks).</li>
  <li><strong>Disarmed in Normal Operation (<code>H_bg = 0</code>):</strong> Crucially, the break-glass reveal path (<code>MRR v1</code>) &mdash; which would allow a committed owner to sweep coins by proving knowledge of their pre-quantum derivation secret without an ECDSA signature &mdash; is <strong>permanently disarmed</strong> (<code>nBreakGlassHeight = 0</code>) in all standard releases. It cannot move a single coin unless the community ever explicitly ratifies and ships an emergency break-glass activation height.</li>
</ol>

<div class="callout amber">
  <p><strong>Insurance you hope never to file a claim on:</strong> Under normal conditions, holders simply migrate directly to <code>mars1z&hellip;</code> using standard transactions. Emergency Rescue exists so that even in a worst-case cryptographic surprise, the Marscoin protocol already has a tested, audited, commit-reveal escape hatch built into the chain's history.</p>
</div>

<h2>6. Why a Two-Stage Upgrade Beats a Rush Hard Fork</h2>

<p>Readers of <a href="/academy/scrypt-vs-randomx">Scrypt vs RandomX: The Mining Algorithm Debate for Mars</a> know that Marscoin's long-term vision also explores CPU-egalitarian RandomX mining and Adaptive Block Weight Limits (ABWL) for a future Martian colony. In fact, both RandomX v2 and ABWL are already implemented and running live on Marscoin's <code>marsqnet</code> post-quantum test network.</p>

<p>So why did <code>v29.0</code> intentionally keep mainnet on merged-mined Scrypt and ship post-quantum cryptography as a <strong>pure Stage 1 soft fork</strong> first?</p>

<ul>
  <li><strong>Zero forced disruption for exchanges, pools, and holders.</strong> A soft fork lets every upgraded node enforce <code>mars1z&hellip;</code> consensus rules immediately at block <code>3,642,000</code> while remaining 100% compatible with existing merged-mining infrastructure and legacy addresses.</li>
  <li><strong>Security stays anchored to Litecoin's Scrypt hashrate today.</strong> As the Academy's mining analysis concluded, borrowed Scrypt security protects Earth-era transactions, votes, and citizenship records at minimal cost while Marscoin's community grows.</li>
  <li><strong>Separating cryptography from consensus politics.</strong> Hard-forking mining algorithms or dynamic block limits deserves deliberate, unhurried community review and governance debate. Securing holders against quantum risk should never be held hostage to those debates.</li>
</ul>

<p>Stage 1 (<code>v29.0</code>) delivers the full cryptographic shield cleanly &mdash; along with <code>BIP34</code> coinbase-height enforcement and pure-integer DarkGravityWave v2 arithmetic verified bit-identical across x86-64 and ARM64 CPUs &mdash; while keeping Stage 2 options battle-tested on <code>marsqnet</code> for when the Republic is ready to deliberate on them.</p>

<h2>7. What Martian Citizens Should Do</h2>

<p>You do not need to rush, panic, or stop using the Martian Republic. Here is the calm, practical sequence for every citizen and node operator:</p>

<ol>
  <li><strong>Today (before block <code>3,642,000</code>):</strong> Keep your savings separate from your active civic address, and avoid reusing legacy addresses for new deposits. Do <em>not</em> attempt to send coins to a <code>mars1z&hellip;</code> address before activation &mdash; updated wallets block pre-activation <code>mars1z&hellip;</code> outputs automatically so coins can never land in an unactivated output.</li>
  <li><strong>Before January 11, 2027 (Node Operators, Pools &amp; Exchanges):</strong> Upgrade <code>marscoind</code> to <strong>Marscoin Core v29.0</strong> from the <a href="https://github.com/marscoin/marscoin/tree/29.x" target="_blank" rel="noopener"><code>29.x</code> release branch</a>. Existing Scrypt AuxPoW calls and legacy address workflows continue seamlessly.</li>
  <li><strong>After block <code>3,642,000</code> activates:</strong> Update your wallet &mdash; Marscoin Core Qt, Electrum-Mars, or the Martian Republic mobile app (MarsWallet) &mdash; verify your seed backup, and use the built-in <strong>Upgrade to Quantum-Safe (<code>mars1z&hellip;</code>)</strong> tool to sweep legacy savings into post-quantum addresses in clean, civic-reserve-safe batches on your own timetable.</li>
</ol>

<blockquote>
  <p>A civilization on Mars cannot wait for an emergency to replace the locks on its vault. By grounding Marscoin's signatures in pure SHA-256 and shipping them quietly years ahead of need, the ledger becomes something rarer than fast or fashionable: built to last.</p>
</blockquote>

</article>

<!-- CONTINUE READING -->
<div class="continue-reading">
  <h3>Continue Learning</h3>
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
