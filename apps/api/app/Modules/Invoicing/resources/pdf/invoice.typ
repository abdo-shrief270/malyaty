// An invoice, A4, in Arabic or English. The data is made by Support\InvoicePdf; typed text comes as Support\Display::lines().
// Sizes and colours are those of the design system.
#let data = json("data.json")
#let is-rtl = data.language == "ar"
#let ink = rgb("#0F172A")
#let soft = rgb("#475569")
#let hair = rgb("#E2E8F0")
#let tint = rgb("#F2F5FA")
#let red = rgb("#B42318")

#set document(title: data.title)
#set page(
  paper: "a4",
  margin: (x: 45pt, top: 48pt, bottom: 54pt),
  background: if data.stamp != none {
    move(dy: 130pt, rotate(-32deg, text(size: 96pt, weight: "bold", fill: if data.is_void { rgb("#FCEBEA") } else { rgb("#F1F4F9") }, data.stamp)))
  },
  footer: context {
    let pages = counter(page).final().first()
    if pages > 1 {
      set text(size: 8pt, fill: soft)
      align(center, box(text(dir: ltr)[#counter(page).get().first() / #pages]))
    }
  },
)
#set text(font: "Cairo", lang: data.language, dir: if is-rtl { rtl } else { ltr }, size: 10pt, fill: ink)
#set par(leading: 0.85em, spacing: 0.85em)

// A number, whatever stands around it.
#let ltr-box(body) = box(text(dir: ltr, body))

// Every second run of a typed line is from left to right. One without a space stays in one piece, or it could end up on two
// lines at a "-" and be copied like that.
#let runs(line) = for (index, run) in line.runs.enumerate() {
  if calc.even(index) { run } else if run.contains(" ") { text(dir: ltr, run) } else { box(text(dir: ltr, run)) }
}
#let direction(line) = if line.dir == "rtl" { rtl } else { ltr }

// A typed line alone in the direction it has, and as much smaller as its longest word needs. Nothing marks a break inside of a
// word: that mark would be in what somebody copies.
#let typed(lines) = lines.map(line => layout(size => {
  set text(dir: direction(line))
  let widest = calc.max(1pt, ..line.runs.map(run => run.split(regex("\s"))).flatten().map(word => measure(text(word)).width))
  set text(size: calc.min(1, size.width / widest) * 1em)
  align(if is-rtl { right } else { left }, runs(line))
})).join()

#grid(
  columns: (auto, 1fr, auto),
  column-gutter: 11pt,
  align: (start + horizon, start + horizon, end + horizon),
  if data.logo != none {
    box(width: if data.sender.lines.len() > 3 { 60pt } else { 48pt }, height: 48pt, align(start + horizon, image(data.logo, width: 100%, height: 100%, fit: "contain")))
  } else {
    box(width: 42pt, height: 42pt, radius: 11pt, fill: ink, align(center + horizon, text(size: 17pt, weight: "bold", fill: white, data.initial)))
  },
  {
    text(size: 13pt, weight: "bold", typed(data.sender.name))
    text(fill: soft, typed(data.sender.lines))
  },
  {
    set par(leading: 1.05em)
    text(size: 22pt, weight: "bold", data.title)
    if data.number != none {
      linebreak()
      text(size: 11pt, fill: soft, box({
        set text(dir: direction(data.number))
        runs(data.number)
      }))
    }
    if data.stamp != none {
      linebreak()
      box(inset: (x: 8pt, y: 4pt), radius: 6pt, fill: if data.is_void { rgb("#FCEBEA") } else { tint }, text(size: 9pt, weight: "semibold", fill: if data.is_void { red } else { soft }, data.stamp))
    }
  },
)

#v(24pt)
#grid(
  columns: (1fr, auto),
  column-gutter: 24pt,
  {
    text(size: 9.5pt, fill: soft, data.labels.to)
    text(size: 12pt, weight: "bold", typed(data.client.name))
    text(fill: soft, typed(data.client.lines))
  },
  grid(
    columns: 2,
    column-gutter: 16pt,
    row-gutter: 9pt,
    ..data.dates.map(((label, day)) => (text(fill: soft, label), text(weight: "semibold", day))).flatten()
  ),
)

#v(26pt)
#table(
  columns: (1fr, auto, auto, auto),
  align: (start, end, end, end),
  inset: (x: 5pt, y: 11pt),
  column-gutter: 20pt,
  stroke: none,
  table.header(
    repeat: true,
    ..(data.labels.for, data.labels.quantity, data.labels.price, data.labels.total).map(label => text(size: 9.5pt, fill: soft, label)),
    table.hline(stroke: 0.8pt + ink),
  ),
  ..data
    .items
    .map(item => (
      table.cell(
        breakable: false,
        {
          text(weight: "semibold", typed(item.title))
          text(size: 9.5pt, fill: soft, typed(item.lines))
        },
      ),
      ltr-box(item.quantity),
      ltr-box(item.price),
      text(weight: "semibold", ltr-box(item.amount)),
      table.hline(stroke: 0.6pt + hair),
    ))
    .flatten()
)

#v(12pt)
#align(end, block(breakable: false, {
  if data.sums.len() > 0 {
    block(inset: (x: 16pt), grid(
      columns: 2,
      column-gutter: 40pt,
      row-gutter: 9pt,
      align: (start, end),
      ..data.sums.map(((label, number)) => (text(fill: soft, label), ltr-box(number))).flatten()
    ))
    v(8pt)
  }
  block(fill: tint, radius: 12pt, inset: (x: 16pt, y: 18pt), {
    set align(horizon)
    let amount = text(size: 21pt, weight: "bold", ltr-box(data.to_pay.number))
    let currency = text(size: 15pt, fill: soft, ltr-box(data.to_pay.currency))
    grid(
      columns: 2,
      column-gutter: 24pt,
      align: horizon,
      text(size: 11.5pt, weight: "semibold", data.to_pay.label),
      if is-rtl { amount + h(6pt) + currency } else { currency + h(6pt) + amount },
    )
  })
}))

#if data.payment_details.len() + data.notes.len() > 0 {
  v(1fr)
  // In one piece, unless somebody typed more lines than a page has.
  block(breakable: calc.max(data.payment_details.len(), data.notes.len()) > 30, width: 100%, above: 24pt, stroke: (top: 0.6pt + hair), inset: (top: 14pt), grid(
    columns: (1fr, 1fr),
    column-gutter: 24pt,
    ..((data.labels.how_to_pay, data.payment_details), (data.labels.notes, data.notes))
      .filter(((label, lines)) => lines.len() > 0)
      .map(((label, lines)) => {
        text(size: 9.5pt, fill: soft, label)
        typed(lines)
      })
  ))
}
