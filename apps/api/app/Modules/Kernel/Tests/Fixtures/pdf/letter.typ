#let data = json("data.json")
#set text(font: "Cairo", lang: data.lang)
#data.text
#if "logo" in data { image(data.logo, width: 1cm) }
