# The Config tab

Tab `0` lists every setting of the project's
[`knossos.json`](../../get-started/project-configuration.md), whether the file
sets it or not, and changes most of them.

![The Config tab: the limits at their defaults, the quality budgets this project sets, and the policies opened, with the marked rule written out in full and explained below](../../images/claude-code/config.png)

## What it shows

The settings stand under their group: limits, god classes, quality budgets,
rules, ignores, suppressions, gates and other. A line gives the setting's name,
the value that holds now, and `default` or `set here`. A setting that is a list
shows how many entries it has; `o` opens it, and folds it again. A rule reads as
a sentence, such as `core may not use shell`.

Under the list, the marked line is explained: what the setting does, its value
beside the default, the range it takes, and whether a change counts right away
or from the next scan.

## Changing a setting

| key | what it does                                                       |
| --- | ------------------------------------------------------------------ |
| `m` | change the marked setting or entry (a click on it does the same)   |
| `n` | add an entry to the marked list                                    |
| `w` | take the marked entry out, or put the marked value back to default |
| `y` | save what the card shows                                           |
| `n` | with a change on the card: leave everything as it was              |

The form asks one field at a time and Enter goes on. Where a field takes a name
the project already has, such as the boundary a rule is about, it offers those
names: click one, or type part of it. A suppression asks for a reason. Changing a
dead-code suppression that is only a name gives it one too.

Nothing is written until you press `y`. First the card shows the setting as it
is now and as it would become, says so when the change makes a check less
strict, and says when it starts to count. Knossos checks the whole file as it
would be, and refuses a change that would leave it invalid, such as removing a
boundary a policy still names. Only the lines the change touches are rewritten;
the rest of the file keeps its order and layout. If the file changed since the
tab read it, nothing is saved and the tab reads it again.

A project without a `knossos.json` gets one on the first change you save.

After a change that only counts from the next scan, a line over the list says a
saved setting waits, with a button to scan now.

## What it does not change

- **Gates and enrichers** name commands that run on your machine, and web roots
  name directories a server publishes. The tab shows them; change them in the file.
- **`knossos.jsonc`** can hold comments, which a rewrite could lose. The tab
  shows its settings and changes none.
- **A policy that both denies and allows** does not fit the form's fields.
- **In [container mode](../../operate/container-mode.md)** the project is
  mounted read-only, so a change cannot be saved.

The same settings are on the command line with
[`knossos config`](../../get-started/project-configuration.md#from-the-command-line).
