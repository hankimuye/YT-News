# M01h3 — expired privacy request cleanup (alpha.15)

Owner requested continued coding and simpler tests; alpha.14 UI approved visually, keyed erasure/re-import test postponed because straightforward key backup and staging recovery procedure still needed. No prior check deemed passed by deferral.

Site-level Privacy screen presents count of expired open privacy fixture requests with manual cleanup when nonzero. Existing administrator + audience capability, readiness check, POST and action nonce required; no subscriber target accepted for this site operation. Single bounded UPDATE closes up to 100 pending/verified requests whose expiry is at or before current UTC and clears subject_key; no history deletion, subscriber modification, key changes or new schema. Existing authorization checks independently reject expired requests. No automatic job. Scan cost, concurrent expiry/verification, error/recovery, actual runtime and complete retention policy/hold/audit remain unqualified. Existing synthetic requests only; no real identity verification or mail.

User smoke: install over alpha.14, open YT News > Privacy; confirm the page shows expired request count or storage status. No need to deliberately wait for expiry or erase any subscriber. Deeper qualification deferred, not waived. M02 locked.

Source 38c7e4bb0464225bf8f98bf591dd42eb4781d061, SHA256 a3ddfae90d60cd0282d8f18993004a1d9df4a8e8e6e8b261a820f8850ba572b2; 18 entries, CRC/exact bytes checked, 18/18 remote blob matches. Static outbound-call scan only; no PHP CLI/WordPress/DB available for runtime/lint. Main unchanged; Forms4YT unchanged.
