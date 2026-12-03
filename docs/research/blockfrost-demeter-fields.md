# Blockfrost vs Demeter response fields

Side-by-side run on 2026-12-03 of every endpoint `src/Blockfrost.php` calls,
against blockfrost.io (`https://cardano-{network}.blockfrost.io/api/v0`) and
Demeter's Blockfrost-compatible port (`https://cardano-{network}.blockfrost-m1.dmtr.host/api/v0`),
mainnet and preprod, free-tier keys, same ids on both sides. Responses were
compared by field name and JSON type, recursively, and by value. Raw JSON was
parsed with its number text kept in mind (`133` vs `133.0`).

Verdict: the two are field-for-field compatible. Nothing is missing on either
side for any field CardanoPress reads, and error bodies are byte-identical. Three
differences can change behaviour and are worth handling; the rest is cosmetic.

## Differences to handle

1. **`assets/{asset}`: Demeter's registry `metadata` is unreliable.** The same
   request returned `metadata: null` and then a full object on consecutive calls
   (mainnet SNEK: object in 3 of 8 Demeter calls, 8 of 8 on Blockfrost; DJED
   flapped the same way; another registry token never had it on Demeter).
   When it is present it is equal to Blockfrost's. Readers of `metadata`:
   `Collection::filteredAsset()` (`metadata.logo` fallback image, only when
   there is no `onchain_metadata.image`) and the roles-manager attribute rule
   with location `metadata`. Treat `metadata` as optional and never cache a null
   from Demeter as final (core caches the whole asset for 12 hours in
   `CoreAction::assetDetails()`, so a flapped null sticks for 12 hours).
2. **`assets/{asset}`: `onchain_metadata` is `{}` instead of `null`** on Demeter
   when the asset has no on-chain metadata (mainnet, 2 of 14 sampled assets).
   After `json_decode(..., true)` that is `[]` versus `null`. All current readers
   use `isset()` or `empty()`, so they behave the same, but a `null` check
   (`=== null`, `is_array()`) would not. Preprod showed no case.
3. **`pools/{id}`: `live_delegators` is a float on Demeter** (`133.0`) and an int
   on Blockfrost (`133`). Both networks. PHP `json_decode` gives `float(133)`,
   so strict-typed code or a `=== 0` / `is_int()` check breaks. Cast with
   `(int)` at the boundary. The stake-pools plugin copies the value straight
   into its data and templates.

## Differences that need no code change

- `epochs/{n}/parameters`: Demeter writes `decentralisation_param` as `0.0` and
  `min_fee_ref_script_cost_per_byte` as `15.0`; Blockfrost writes `0` and `15`.
  Neither is declared nor read by CardanoPress. Every field `protocolParameters()`
  maps is present with the same type and value on both (including `min_utxo`).
- `assets/{asset}`: `onchain_metadata_standard` is `null` on Demeter for CIP-25
  assets (9 of 10 mainnet CIP-25 samples; Blockfrost says `CIP25v1`). Same for the
  CIP-68 case: both say `CIP68v3`. Not declared, not read. Preprod matched.
- Key order inside objects differs (Demeter sorts keys alphabetically, including
  inside `onchain_metadata`). Values are equal; only order-sensitive code such as
  `array_key_first($data['onchain_metadata'])` could see it. The one reader,
  `Collection` (single policy-keyed CIP-25 wrapper check at
  `Collection::shouldSkip()`), is not affected because it tests count first.
- `epochs/{n}/stakes/{pool}?page`: same members and same pages (100 per page,
  page 2 had 33 on mainnet, empty page past the end), but the order inside a page
  differs. Each provider returned the same order on repeat calls. The ISPO
  exporter keys by `stake_address`, so order does not matter.
- Wrong-network id: Blockfrost answers 400 (`Invalid address for this network ...`
  for `addresses/`, `Invalid or malformed stake address format.` for `accounts/`);
  Demeter answers 404 `The requested component has not been found.`. Callers only
  test `200 === lastStatus()`, so both read as a failed call.
- Live values drift slightly (pool `live_size`, `active_size`, latest block and
  epoch counters). That is caching, not a schema difference.

## Identical on both providers

Same fields, types and values, mainnet and preprod unless noted:

| Endpoint | Result |
|---|---|
| `blocks/latest` | identical shape; values 1 block apart (timing) |
| `epochs/latest` | identical shape |
| `epochs/{n}/parameters` | identical apart from the two float spellings above (checked for the current epoch and 30 epochs back) |
| `addresses/{addr}` | identical |
| `accounts/{stake}` | identical, incl. nulls for an unregistered account |
| `accounts/{stake}/history?page&order` | identical rows and order for `asc`, `desc`, page 1 and 2 |
| `accounts/{stake}/addresses/assets?page` | identical; page 1 has 100, page 2 has 98, page 3 is `[]` (mainnet) |
| `pools/{id}/metadata` | identical; a pool without metadata gives `{}` on both (preprod) |
| `pools/{id}` | identical apart from `live_delegators` |
| Errors | 404 for an unknown address, account or asset, 400 for a malformed address, stake address or pool id; same JSON body (`status_code`, `error`, `message`) on both |

## Declared types that do not match the real response (both providers)

These are errors in the `@phpstan-type` blocks in `src/Blockfrost.php`, not
provider differences. They are worth fixing together with the 2.0 type pass:

| Type | Field | Declared | Actual |
|---|---|---|---|
| `BlocksLatest` | `next_block` | `string` | `null` on the tip block |
| `EpochParameters` | `max_val_size` | `int` | string |
| `EpochParameters` | `price_mem`, `price_step` | `int` | float |
| `AccountDetails` | `active_epoch`, `pool_id`, `drep_id` | `int` / `string` / `string` | `null` for an unregistered account |
| `AccountDetails` | `registered` | absent | `bool` |
| `PoolInfo` | `live_stake`, `active_stake`, `declared_pledge`, `live_pledge`, `fixed_cost` | `int` | numeric string |
| `PoolInfo` | `calidus_key` | absent | present |
| `PoolDetails` | all fields | required | `{}` for a pool without metadata |
| `Asset` | `metadata` | `AssetMetadata` | `null` unless in the token registry |
| `Asset` | `initial_mint_tx_hash`, `mint_or_burn_count`, `onchain_metadata_standard`, `onchain_metadata_extra` | absent | present |

`AssetMetadata`, `AddressDetails`, `AccountHistory`, `EpochsLatest` and the
remaining fields matched.

## Fields the callers read

- `blocks/latest`: `epoch`, `slot` (`protocolParameters()`).
- `epochs/latest`: `epoch` (core delegation check, ISPO rewards).
- `epochs/{n}/parameters`: `min_fee_a`, `min_fee_b`, `min_utxo`, `pool_deposit`,
  `key_deposit`, `max_val_size`, `max_tx_size`, `coins_per_utxo_size`,
  `price_mem`, `price_step`, `collateral_percent`, `max_collateral_inputs`.
- `epochs/{n}/stakes/{pool}`: `stake_address`, `amount` (ISPO exporter, paged by 100).
- `addresses/{addr}`: `amount[].unit`, `amount[].quantity`, `stake_address`.
- `accounts/{stake}`: `active`, `pool_id`, `controlled_amount`; the whole object
  is stored as the user's account info.
- `accounts/{stake}/history`: `pool_id`, `amount`, `active_epoch` (paged by 100).
- `accounts/{stake}/addresses/assets`: `unit`, `quantity` (paged by 100).
- `pools/{id}`, `pools/{id}/metadata`: every declared field, merged and passed to
  templates.
- `assets/{asset}`: `asset_name`, `policy_id`, `onchain_metadata` (`image`, `name`,
  arbitrary keys for role rules), `metadata` (`logo`, arbitrary keys).

## Method and limits

- Ids: mainnet pool `pool14mm59...c6` (tip block leader), stake accounts with 100+
  assets and with 200+ epochs of history, one CIP-25 NFT and SNEK (CIP-25
  fungible with registry data); preprod equivalents. Preprod had no fungible
  token with registry metadata among sampled assets, so the `metadata` object
  was only compared on mainnet.
- Asset-flapping figures come from 8 repeated Demeter calls on one asset plus a
  sample of 14 recent mainnet assets; counts are indicative, not rates.
- Only the Demeter free tier was tested; a paid tier may route differently.
