"""Runs one short Python snippet from an exam question and reports what it printed.

Called by App\\Services\\PythonRunner as `python3 -I -S run_snippet.py` with
{"code": "...", "var": "x" | null} on stdin; writes one JSON object to stdout:

  {"status": "ok", "stdout": "...", "error": null | "TypeError", "value": null | "repr"}
  {"status": "rejected" | "unsupported" | "limit", "reason": "..."}

The snippet is untrusted (an AI wrote it). It runs only after the AST check
below accepts it, under OS resource limits, with a short list of harmless
builtins and nothing else: no imports, no files, no dunder or frame
attributes - the usual ways out of a restricted exec. The PHP side adds a
wall-clock timeout and kills the process.
"""

import ast
import io
import json
import string
import sys

MAX_CODE = 5000
MAX_OUTPUT = 10000

# Names a snippet may not even mention.
FORBIDDEN_NAMES = {
    "open", "exec", "eval", "compile", "__import__", "globals", "locals", "vars",
    "getattr", "setattr", "delattr", "breakpoint", "help", "exit", "quit",
    "memoryview", "dir",
}
# Attributes that reach frames, code or globals without a dunder.
FORBIDDEN_ATTR_PREFIXES = ("f_", "gi_", "cr_", "ag_", "tb_", "co_")
FORBIDDEN_ATTRS = {"mro", "format_map", "func_globals", "func_code"}
FORBIDDEN_NODES = (
    ast.Import, ast.ImportFrom, ast.With, ast.AsyncWith, ast.AsyncFor,
    ast.AsyncFunctionDef, ast.Await,
)


class Rejected(Exception):
    pass


class Unsupported(Exception):
    pass


class OutputLimit(Exception):
    pass


def check(tree):
    for node in ast.walk(tree):
        if isinstance(node, FORBIDDEN_NODES):
            raise Rejected(type(node).__name__)
        if isinstance(node, ast.Name):
            if node.id == "input":
                raise Unsupported("input")
            if node.id in FORBIDDEN_NAMES or "__" in node.id:
                raise Rejected("name " + node.id)
        elif isinstance(node, ast.Attribute):
            if node.attr in FORBIDDEN_ATTRS or node.attr.startswith(FORBIDDEN_ATTR_PREFIXES) or "__" in node.attr:
                raise Rejected("attribute " + node.attr)
            # "{0.__class__}".format(x) reaches attributes from inside a string:
            # only a literal format string with no attribute fields may be formatted.
            if node.attr == "format":
                if not (isinstance(node.value, ast.Constant) and isinstance(node.value.value, str)):
                    raise Rejected("format on a non-literal")
                try:
                    fields = [f for _, f, _, _ in string.Formatter().parse(node.value.value) if f]
                except ValueError:
                    raise Rejected("bad format string")
                if any("." in f for f in fields):
                    raise Rejected("format field")
        elif isinstance(node, (ast.FunctionDef, ast.ClassDef)):
            # def __init__/__str__ are ordinary class code; anything else dunder is not.
            if "__" in node.name and node.name not in ALLOWED_DUNDER_DEFS:
                raise Rejected("def " + node.name)
        elif isinstance(node, ast.keyword) and node.arg and "__" in node.arg:
            raise Rejected("keyword " + node.arg)
        elif isinstance(node, ast.Constant) and isinstance(node.value, str) and "__" in node.value:
            raise Rejected("dunder string")


ALLOWED_DUNDER_DEFS = {
    "__init__", "__str__", "__repr__", "__len__", "__eq__", "__lt__", "__gt__", "__le__", "__ge__",
    "__add__", "__sub__", "__mul__", "__contains__", "__iter__", "__next__", "__getitem__", "__bool__",
}

SAFE_BUILTINS = [
    "print", "range", "len", "int", "str", "float", "bool", "list", "dict", "set", "tuple", "frozenset",
    "sorted", "reversed", "sum", "min", "max", "abs", "round", "enumerate", "zip", "map", "filter", "any",
    "all", "chr", "ord", "divmod", "pow", "isinstance", "issubclass", "type", "repr", "format", "hex", "bin",
    "oct", "iter", "next", "slice", "complex", "hash", "id", "callable", "object", "super", "property",
    "staticmethod", "classmethod", "bytes", "bytearray", "ascii", "True", "False", "None",
    "NotImplemented", "Ellipsis",
    "BaseException", "Exception", "ArithmeticError", "AssertionError", "AttributeError", "IndexError",
    "KeyError", "LookupError", "NameError", "NotImplementedError", "OverflowError", "RecursionError",
    "RuntimeError", "StopIteration", "TypeError", "UnboundLocalError", "ValueError", "ZeroDivisionError",
    "UnicodeError", "MemoryError",
]


def limit():
    try:
        import resource
    except ImportError:
        return
    for name, value in (
        ("RLIMIT_CPU", (2, 2)),
        ("RLIMIT_AS", (256 * 1024 * 1024,) * 2),
        ("RLIMIT_DATA", (256 * 1024 * 1024,) * 2),
        ("RLIMIT_FSIZE", (0, 0)),
        ("RLIMIT_NOFILE", (8, 8)),
        ("RLIMIT_CORE", (0, 0)),
    ):
        key = getattr(resource, name, None)
        if key is None:
            continue
        try:
            resource.setrlimit(key, value)
        except (ValueError, OSError):
            # macOS refuses RLIMIT_AS; the wall-clock timeout still holds.
            pass


class Capped(io.StringIO):
    def write(self, s):
        if self.tell() + len(s) > MAX_OUTPUT:
            raise OutputLimit()
        return super().write(s)


def run(code, var):
    tree = ast.parse(code, "<snippet>", "exec")
    check(tree)
    if var is not None and (not var.isidentifier() or "__" in var):
        raise Rejected("var")

    import builtins
    safe = {name: getattr(builtins, name) for name in SAFE_BUILTINS if hasattr(builtins, name)}
    # Class statements need it; it is not reachable by name from the snippet.
    safe["__build_class__"] = builtins.__build_class__
    scope = {"__builtins__": safe, "__name__": "__main__"}

    out = Capped()
    real = sys.stdout
    sys.stdout = out
    error = None
    try:
        exec(compile(tree, "<snippet>", "exec"), scope)
    except OutputLimit:
        raise
    except MemoryError:
        raise
    except RecursionError:
        error = "RecursionError"
    except BaseException as e:  # the snippet's own error is the answer to "hansı xəta"
        error = type(e).__name__
    finally:
        sys.stdout = real

    value = None
    if var is not None and error is None and var in scope:
        value = repr(scope[var])
        if len(value) > MAX_OUTPUT:
            raise OutputLimit()
    return {"status": "ok", "stdout": out.getvalue(), "error": error, "value": value}


def main():
    raw = sys.stdin.read(MAX_CODE * 4 + 1000)
    limit()
    try:
        data = json.loads(raw)
        code = str(data.get("code", ""))
        var = data.get("var")
        if len(code) > MAX_CODE:
            raise Unsupported("too long")
        result = run(code, var if isinstance(var, str) and var else None)
    except SyntaxError as e:  # IndentationError too: "hansı xəta" may be asking exactly that
        result = {"status": "ok", "stdout": "", "error": type(e).__name__, "value": None}
    except Rejected as e:
        result = {"status": "rejected", "reason": str(e)}
    except Unsupported as e:
        result = {"status": "unsupported", "reason": str(e)}
    except (OutputLimit, MemoryError):
        result = {"status": "limit", "reason": "output or memory"}
    except Exception as e:  # anything else: not a result we can trust
        result = {"status": "unsupported", "reason": type(e).__name__}
    sys.stdout.write(json.dumps(result))
    sys.stdout.flush()


if __name__ == "__main__":
    main()
