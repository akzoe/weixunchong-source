# Payment checkout

首页提交后到确认付款页核对金额、套餐、宠物、倒计时和可用支付方式，停在点确认付款之前。回跳只证明页面到了，不证明钱已付。

## Sub-features

- `checkout-land` lands on `/app/payment/checkout` with summary, amount, countdown and available method labels.
- `checkout-methods` clicks each available method label once; no available method is its own state.
- `checkout-back` returns to `/app/` with no query.

## How to get to it (user POV)

- Home submit into checkout, driven by `node .cursor/skills/verify-weixunchong/scripts/submit-home-checkout.js`.
- `/app/orders` pending card `继续支付：待付款的它` into the same confirm page.

## Driving it with Playwright

Preconditions: doctor green on a DB-prepared instance.

- **Land.** From home, run `node .cursor/skills/verify-weixunchong/scripts/submit-home-checkout.js`. It exercises form, summary, amount, countdown, method labels and back navigation. Keep `home-after-submit.json` and the screenshots. Summary shows the chosen plan and pet, no raw phone; extra details start folded.
- **Second entry.** Separately follow 继续支付 from the orders page. The first hop can carry an order number; wait for the final checkout URL with only its opaque ID and optional method. Record which entry and user agent were actually exercised.
- **Methods.** Click each visible method label once and record selection, amount and value per label. No available methods is a distinct state: record it, do not claim selection coverage.
- **Back.** Verify the visible back arrow returns to `/app/` without a query.
- **Stop.** Never click `#xcPayConfirm`. Never construct a checkout ID, hand off to a provider, or treat a browser return as payment evidence.

算过：`home-after-submit.json` 证明落地、倒计时和返回编辑，再加每个入口各自的截图；两条入口分开记录，不互相代替。

## Gotchas

First hop 的订单号不是终点，终点只认不透明 ID 加可选 method 的最终 URL。浏览器回跳没有支付证明力，付款真相在渠道回执和订单状态。
