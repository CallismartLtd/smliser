# Example Greeter Add-on

An example Smart License Server extension that depends on
[Example Greeter](../example-greeter). When enabled it adds a public text page
at `/example-greeter/addon`, built with a class from Example Greeter.

It shows how dependencies work: the add-on cannot be enabled before Example
Greeter, and Example Greeter cannot be disabled while the add-on is enabled.

See [../README.md](../README.md) to build, install and try it.
