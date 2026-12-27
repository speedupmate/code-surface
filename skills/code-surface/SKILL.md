---
name: code-surface
description: Indexed facts about Magento, Mage-OS, Hyvä Theme and Magewire versions, without having their code. Use for an upgrade, to check an extension or theme for compatibility, to compare releases, to find which of your codebases use something, or to verify that a class, signature, event, template, column, endpoint or setting exists in a version before writing code against it.
---

# code-surface

An index of what every indexed release declares and, where set up, of whole codebases. Use it instead of memory for any statement about what a version contains or what changed.

| Question | MCP tool | CLI |
| --- | --- | --- |
| Is this extension or theme affected by an upgrade? | `check_extension` | `check <path>` |
| What differs between two Magento or Mage-OS releases, or in one core module? | `compare_releases` (`package`) | `compare <from> <to> --package=<name>` |
| What changed in a Hyvä or Magewire package? | `diff` | `diff <package> <from> <to> --shared-notes` |
| Does this exist in version X, with which signature, in which module? | `get_surface` | none |
| Which of our codebases use or declare this? | `search_codebases` | `codebase find <words>` |
| Which versions, which reports are there? | `list_versions`, `list_checks` | `versions <package>`, `checks` |

Prefer the MCP tools. The CLI is `php {code-surface-path}/bin/code-surface <command>`, run from the root of the Magento codebase; `{code-surface-path}` is two folders above the real path of this skill's folder, or in the command of the MCP server `code-surface`. Never guess it: ask. If a call fails or data seems missing, run `doctor`.

**Before you check an extension or theme, plan an upgrade, or fix a finding, read [checking.md](checking.md).** It says how to read the answer and what the check does not see.

## Looking something up

One call answers most questions:

| You want | Call `get_surface` with |
| --- | --- |
| Which module of a release has X | `version: "2.4.9"`, `query: "X"`, no `package` |
| The signature of a method in two versions | `package`, `version: "1.13.4,3.8.1"`, `query: "Component::reset"` |
| Since which version X exists | `package`, `version: "all"`, `query: "X"`: each line ends with the versions that have it |
| A setting and its default in some releases | `version: "2.4.6,2.4.9"`, `kind: "config"`, `query: "enable_guest_checkout_login"` |
| What was added between two releases | not `get_surface` but `compare_releases` with `kind`, `change: "added"` and `package` or `query`; without `package` it covers all modules |

Every line of an answer is kind, key, details, file with line. Every word of `query` must occur in the key; if no key has them, lines with them in the details are given, such as the endpoints a class serves. Search the shortest unique name, without a sentence around it. Hyvä and Magewire packages are always named. If `next_offset` is set, there is more: ask again with that `offset`, or a higher `limit` (up to 200).

| `kind` | Example of a key |
| --- | --- |
| `php-api` | `method:Magento\Quote\Api\CartRepositoryInterface::get` |
| `magento-events` | `dispatch:sales_order_place_after` |
| `di` | `preference:global/Magento\Catalog\Model\ProductMutexInterface` |
| `layout` | `element:frontend/catalog_product_view/block:product.info.media.image` |
| `templates` | `template:frontend/Hyva_Theme::ui/loading.phtml` |
| `config` | `field:catalog/frontend/default_sort_by_order` |
| `db-schema` | `table:quote`, `column:quote/customer_email`, `constraint:quote/PRIMARY`, `index:quote/QUOTE_IS_ACTIVE` |
| `cron` | `job:default/sales_clean_quotes` |
| `webapi` | `rest:GET/V1/products/:sku` |
| `graphql` | `field:Mutation/placeOrder`, `type:Cart`, `value:SortEnum/ASC` |
| `acl` | `resource:Magento_Catalog::products` |
| `queue` | `topic:product_action_attribute.update`, `consumer:`, `publisher:`, `binding:`, `broker:` |

Other kinds: `routes`, `js-events`, `magewire`.

- A method that a class only inherits is given with `(inherited by …)` when its trait or parent is in the same package.
- Several modules can declare parts of one table or GraphQL type. The table item with `creates: true` is in the module that creates it.
- Magento modules are `magento/module-<name>`. The framework is split by folder: `magento/framework.cache`; `magento/framework.root` has the classes directly in it, such as `DataObject`.
- Details that are null, empty or off are left out of the answer.

## Searching your own codebases

`search_codebases` names every codebase with a match. A line is what it is, the name, details, and file with line. It shows 5 lines per codebase; set `limit: 50` to see them all.

| You want | `query` |
| --- | --- |
| Who uses or declares a name | the name alone: `TagScope`, `cms_block_save_after` |
| Plugins, preferences, observers | `plugin CartManagementInterface`, `preference Magento`, `observer sales_order_place_after` |
| Subclasses, implementations | `extends AbstractMethod`, `implements ArgumentInterface` |
| Tables, columns, foreign keys | `table: quote`, `column: quote`, `references=customer_entity` |
| Cron jobs with their times, REST endpoints, GraphQL fields, queues | `cron`, `webapi`, `graphql Query`, `queue consumer` |
| Who asks for a permission | `acl Magento_Sales::actions_view` |
| Composer requirements | `requires magento2-theme-module` |

Before you answer "nobody" or "only these":

1. `lines_per_word` in an empty answer says which word has no line. Search again without it.
2. For a method, also search its name alone: calls in a chain are listed with the first class (`Session::getQuote->collectTotals`), calls on an object of unknown class as `untyped-call ?::method`. Those are possible uses; name them apart.
3. A class can be used through its interface or a parent class. Search for these, too.

## Limits

- **Not in the index:** what a method does inside, CSS, tests, and the requests templates and JavaScript send to REST or GraphQL. Do not search for them here: read the file, or say that it was not read.
- "No findings" does not mean that nothing changed: changed behavior behind the same signature is not reported.
- Adobe Commerce, Page Builder and AWS S3 modules are not in the shared data. A package without data (`packages_without_data`) is unknown, not unchanged.
