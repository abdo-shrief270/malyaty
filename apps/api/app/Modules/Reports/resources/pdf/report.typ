// A report, A4, in Arabic or English. The data is made by Files\PdfWriter; typed text comes as { text, dir }.
// Sizes and colours are those of the design system.
#let data = json("data.json")
#let is-rtl = data.language == "ar"
#let ink = rgb("#0F172A")
#let soft = rgb("#475569")
#let hair = rgb("#E2E8F0")
#let tint = rgb("#F2F5FA")
#let primary = rgb("#1D56E8")

#set document(title: data.title)
#set page(
  paper: "a4",
  margin: (x: 45pt, top: 48pt, bottom: 60pt),
  footer: {
    set text(size: 8pt, fill: soft)
    grid(
      columns: (1fr, auto),
      data.labels.made,
      context box(text(dir: ltr)[#counter(page).get().first() / #counter(page).final().first()]),
    )
  },
)
#set text(font: "Cairo", lang: data.language, dir: if is-rtl { rtl } else { ltr }, size: 10pt, fill: ink)
#set par(leading: 0.7em, spacing: 0.7em)

// A number, whatever stands around it.
#let number(body) = box(text(dir: ltr, body))

// Typed text in its own direction, on the side of the page it belongs to.
#let typed(cell) = {
  set text(dir: if cell.dir == "rtl" { rtl } else { ltr })
  align(if is-rtl { right } else { left }, cell.text)
}

#text(size: 11pt, fill: soft, typed(data.workspace))
#v(2pt)
#text(size: 21pt, weight: "bold", data.title)
#v(6pt)
#grid(
  columns: (auto, 1fr),
  column-gutter: 18pt,
  row-gutter: 7pt,
  ..data.facts.map(((name, value)) => (text(fill: soft, name), text(weight: "semibold", typed(value)))).flatten()
)
#v(18pt)

#let has-bars = data.bars != none
#let heads = data.columns.map(name => text(size: 9.5pt, fill: soft, name))
#let cells(row, weight: "regular") = (
  text(weight: weight, typed(row.first())),
  // What was asked for stands out: the amount beside its bar, or what is left of the two before it.
  ..row.slice(1).enumerate().map(((at, cell)) => text(weight: if weight == "regular" and at == (if has-bars { 0 } else { row.len() - 2 }) { "semibold" } else { weight }, number(cell.text))),
)
#let with-bar(row, bar) = if has-bars { (row.first(), bar, ..row.slice(1)) } else { row }

#table(
  columns: (if has-bars { 1.1fr } else { 1fr }, ..if has-bars { (1.3fr,) }, ..data.columns.slice(1).map(_ => auto)),
  align: (at, _) => if at == 0 { start + horizon } else if has-bars and at == 1 { start + horizon } else { end + horizon },
  inset: (x: 5pt, y: 8pt),
  column-gutter: 8pt,
  stroke: none,
  table.header(
    repeat: true,
    ..with-bar(heads, []),
    table.hline(stroke: 0.8pt + ink),
  ),
  ..data
    .rows
    .enumerate()
    .map(((at, row)) => (
      ..with-bar(
        cells(row),
        if has-bars { box(width: data.bars.at(at) / 1000 * 100%, height: 9pt, fill: primary, radius: if is-rtl { (left: 2pt) } else { (right: 2pt) }) },
      ),
      table.hline(stroke: 0.6pt + hair),
    ))
    .flatten(),
  ..if data.total != none { with-bar(cells(data.total, weight: "bold"), []) },
)

#if data.note != none { text(size: 9pt, fill: soft, data.note) }

#if data.handed_over.len() > 0 {
  v(18pt)
  block(breakable: false, width: 100%, fill: tint, radius: 12pt, inset: (x: 16pt, y: 16pt), {
    text(size: 12pt, weight: "bold", data.labels.handed_title)
    linebreak()
    text(size: 9.5pt, fill: soft, data.labels.handed_note)
    v(6pt)
    grid(
      columns: (1fr, auto),
      row-gutter: 9pt,
      align: (start, end),
      ..data.handed_over.map(((name, amount)) => (
        typed(name),
        {
          let sum = text(weight: "semibold", number(amount))
          let currency = text(size: 9pt, fill: soft, data.currency)
          if is-rtl { sum + h(4pt) + currency } else { currency + h(4pt) + sum }
        },
      )).flatten()
    )
  })
}
