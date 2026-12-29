# Weixunchong Product Experience

Use these names. If a needed term is missing, say so; do not invent a synonym.

## Surfaces

**Homepage design baseline.**
The verified rendered homepage in the current working tree. The product's reference design language.
_Avoid_: HEAD homepage, homepage template

**Visible page.**
An independently rendered page or user-reachable status, result, or error state, including front, public, admin, legal, and internal-index surfaces. Excludes APIs, callbacks, redirects, partials, downloads, and development-only prototypes.
_Avoid_: route, endpoint, view file

**Confirm-and-pay page.**
The independently visible page after a live homepage submit whose job is amount, remaining time, plan/pet subject, and payment methods before a provider session starts.
_Avoid_: 支付恢复, checkout endpoint, handoff page, provider handoff as a page name

**Native payment sheet.**
The WeChat or Alipay host UI after the owner confirms pay on the Confirm-and-pay page. On the production runtime copy inside WeChat, seeing that sheet then aborting without a completed charge is purchase-chain proof.
_Avoid_: provider handoff, JSAPI as a visible-page name, Chromium as WeChat

## Design law

**Unified design language.**
Shared visual roles and interaction semantics across visible pages. Pages need not copy homepage layout or density.
_Avoid_: identical layout, homepage clone

**Justified exception.**
A documented difference from the homepage design baseline required by a page's user goal, content form, operational density, medium, or host constraint.
_Avoid_: inconsistency, special case

**Class justified exception.**
A justified exception that covers every visible page in a group that shares a job, content form, or operational density. Record it once.
_Avoid_: admin exempt from review

**Design extension.**
A reusable, state-complete addition for a visible-page need not represented by the homepage baseline, installed WeUI patterns, or existing project design law. A human must approve extensions that change user consequences.
_Avoid_: one-off styling, page patch, automatic redesign

**Interaction family.**
Visible elements that share one user meaning, state model, and behavior across pages, even when layouts differ.
_Avoid_: CSS selector group, page section

**Page matrix.**
The mapping from each visible page to its primary goal, interaction families, reachable states, justified exceptions, and required evidence. SSOT is `implementation-notes.html`.
_Avoid_: route list, screenshot list

**Page-matrix proof.**
Live arrival capture that makes one Page matrix row confirmable: a verify-weixunchong screenshot plus capture JSON (`finalUrl`, title, heading, status) and the view file, on the isolated verify stack. Not a completed buy or pay journey.
_Avoid_: P01-P38 snapshot, source-only review, full feature drive

## Runtime vs development

**Production runtime copy.**
Filesystem copy reduced to files, production dependencies, configuration boundaries, and mutable state needed to serve production journeys. Not the development repository.
_Avoid_: production repo, deploy files

**Development asset.**
A source-controlled or local file needed to continue development, verification, governance, or handoff, but not needed to serve the production runtime copy.
_Avoid_: junk, unused file

**Runtime state.**
Mutable data a running application reads or writes: locks, replay protection, metrics, caches, uploads, operational logs. Exclusion from deployment does not make it disposable.
_Avoid_: temp file, generated file

**Regenerable artifact.**
An output reproducible from an identified source and command without losing unique evidence, credentials, or user data.
_Avoid_: cache, safe to delete

**Evidence family.**
Verification artifacts that answer the same acceptance question for the same surface. Keep the latest successful and latest failed result unless a named canonical baseline is still in its retention window.
_Avoid_: screenshot folder, all test output

**WeChat-host purchase evidence.**
An Evidence family captured inside WeChat on the production runtime copy for the live homepage buy path, including Confirm-and-pay page, Native payment sheet then abort, 「我的」/订单, and one live-path exception. Distinct from Page-matrix proof and from local verify-stack captures.
_Avoid_: health-poll as host proof, local Chromium as WeChat

## Product tracks

**Managed delivery job receipt.**
A durable per-material artifact record. Private ready requires all three receipts. Generation failure cannot be published. Time estimates are not completion evidence.
_Avoid_: clock progress, assumed generated

**Private material claim.**
Owned paid materials are managed in the order detail; reads bind to WeChat `owner_openid`, including claimed purchases without a historical order row. The materials URL remains a private claim and compatibility entry. Anonymous recovery is stored phone plus short-lived HMAC OTP plus bind CAS. Order number or phone alone is not authorization.
_Avoid_: claim by order id

**Public material lifecycle.**
Materials stay private until owner publish or independent immediate-public consent. Public pages use opaque ids and noindex. Clues are a separate `wx_pet_delivery_clues` record, not a generation job.
_Avoid_: public by default, clue-as-job

**Managed funds after-sales.**
Expedite is owner-idempotent. Unavailable delivery needs structured admin authorization before refund. Refunds stay per payment intent through existing execution and notify. Admin money actions keep secondary password and audit. No batch approve.
_Avoid_: batch refund, browser unpaid claim

**Dual delivery truth.**
The live homepage path creates `wx_pet_deliveries` at checkout. Historical voucher orders remain unmanaged. Voucher publish stays deleted. The two tracks do not share completion evidence.
_Avoid_: merged order table, voucher auto_use as live path

**User-facing vocabulary.**
Visible UI copy uses 凭证/凭证码 for the historical purchase credential, 订单号 for the order identifier, 工具包 plus plan `name_short` tier names for the purchased item, 「我的」 for the account page, 付款结果 for the payment-return page name, and 丢失时间 / 丢失地区 / 丢失位置 / 寻宠启事正文 for owner-side lost-pet fields.
_Avoid_: 卡券, 卡号, 寻宠号, 用户中心, 托管, 套餐 as a product name, 寻宠服务 as a product name, 支付恢复 as a page name, 走失日期, 走失区域, 走失地点, 详细地点, 宠物特征, 寻宠说明

**Admin refund evidence vocabulary.**
The refund review evidence dialog labels the executable amount 退款（全额执行） when refund_amount equals the original payment and 退款（按申请金额执行） when it is lower, explains that basis under the 执行口径 row, and renders the 诉求提示 row only when the request reason carries partial-refund semantics. 诉求提示 is advisory for the reviewer; it never blocks approval or changes the executed amount.
_Avoid_: 执行范围, 退款口径, 诉求备注, 部分退款提示, 退款（部分执行）, partial refund as an executable scope
