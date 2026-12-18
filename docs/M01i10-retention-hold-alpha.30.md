# M01i10 — Site-local retention hold (alpha.30)

18 December 2026. Development candidate only; M01 acceptance and M02 remain locked.

## Scope
Privacy overview now offers a persistent site-wide staging hold. Setup/privacy permissions, POST nonce, explicit acknowledgment and a current state revision are required. Separate versioned non-autoloaded option, direct read under the existing marker lock to avoid stale option-cache snapshots, exact readback after change. Absent option means never enabled and inactive; malformed or failed reads block the three protected operations. Existing unused-profile cleanup, verified synthetic erasure and journal retention cleanup all check the hold after marker lock acquisition and before writes. Release does not itself remove data. Expired authorization and risk cleanup, suppression, correction and other non-removal administration remain available. No per-record hold, independent hold-change audit history, backup protection, full legal-hold enforcement, protection against host modification or downgrade, automatic release or live send. No real data or actual hold operation executed.

## Verification
Package: YT_News_0.1.0-alpha.30.zip. SHA-256: 64dd453d534ece05ea9809a6e8e9bdbd76e3fdf612ac504536f70d652edbfd70. Source commit: 19aa171aba4774fd321f054fc5f324e2a1a9a697. All 23 archive files match source Git blobs; CRC and static hold guard/permission/revision/nonce and outbound checks pass. PHP CLI and WordPress/MySQL runtime unavailable here. No actual staging modification, runtime qualification or sending. Forms4YT unchanged, main verified unchanged at 473dad14114d13854f14eb3c82188ca8d70b23f8 before this record. No merge or other milestone authorized.
