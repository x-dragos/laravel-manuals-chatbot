# Laravel manuals chatbot package

Package core is host-independent: no App imports, sessions, policies, UI, routes, fixed host directories, credentials, operational tools or implicit corpus scope. Host policy supplies every nonempty CorpusScope. Never infer authorization from source metadata.

Preserve immutable published generations and citation text. Reserve desired generation/revision before build; provider I/O stays outside database transactions. Publish only the latest reserved complete generation. Keep old published revisions readable; failed or superseded unpublished builds are never source-readable. Scope every search, vector comparison, neighbor expansion and source read before returning evidence.

Embeddings/chat require explicit separate enable flags and pinned provider/model/dimensions. Keys do not enable paid work. Validate embedding arrays before native PostgreSQL queries. Do not pass text into vector helpers (that implicitly invokes the provider).

Laravel13/PHP8.5 and Laravel AI0.11 APIs must be verified using Laravel Boost plus installed source. Non-Laravel APIs use Context7; cache results under ignored docs/. No DB runners until an explicit isolated test database has been verified and the host coordinator grants the runner. Use real PostgreSQL for persistence/vector/full-text integration; pure unit tests need no application. No paid calls or fixture application.

One writer owns package files. Host owns application authorization, routes, UI and runtime setup. README is tracked, docs/ work artifacts are ignored. Do not commit, push, deploy or make provider calls without explicit authorization.
