---
term: "Theme"
aliases: ["themes", "tema"]
translation: "tema"
---

A theme is a module that draws how a page looks: the header, the footer and
the composition of the content the kernel hands it.
It is authored in `modules/Themes/<Name>/` and installed under
`src/Modules/Themes/<Name>`.

A theme may not import a content module such as Blog.
Otherwise Blog could only be removed after the theme that still needs it.
