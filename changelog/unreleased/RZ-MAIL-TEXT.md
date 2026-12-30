# RZ-MAIL-TEXT: subjects and names in every language arrive readable

## Fixed
- `Mailer` wrote the subject, the names of senders and recipients and the names of attached files into the headers of the
  mail as they were. Those headers hold ASCII only, unless both mail servers agree on more. So a mail server could change
  Chinese or accented text to question marks or other characters, or refuse the mail. Now the mail encodes such text
  (RFC 2047, and RFC 2231 for the names of files), and mail programs show it as it was written. A very long
  encoded name of a file goes in numbered parts, so that its line does not become longer than allowed.
- A name goes encoded with quotes around it and without them. The addresses never change.
- With a name that is not ASCII, each address of the header gets a line of its own.
- Half a character, as at the end of a text that a program has cut, goes as the sign for that (U+FFFD). The rest of the text
  stays readable.
- A mail with an attached file stopped with an error where PHP has no `fileinfo` extension, as is usual on Windows. Now
  the file goes as `application/octet-stream` there.
- `from()` and `setCharset()` take line breaks out of their values. A line break there wrote further headers into the mail.

## Unchanged
- Headers that are ASCII already go out as before, also a subject that a program has encoded itself.
- The text of the mail itself: it was encoded before.

## Good to know
- The encoded text names the charset of `setCharset()`, `utf-8` by default. Text in another charset goes as one long word,
  because it cannot be cut safely.
