<?php

namespace conversion;

use conversion_handler;
use enter_php_listener;
use leave_php_listener;
use signaller;

class merge_adjacent_statements implements conversion_handler, enter_php_listener, leave_php_listener
{
    const DEBUG = false;

    protected $stream;
    protected ?signaller $signaller = null;
    protected array $buffers = [];
    protected bool $has_statement = false;
    protected bool $in_php = false;
    protected bool $just_entered = false;
    protected bool $just_left = false;
    protected bool $leaving = false;
    protected bool $suppress = false;
    protected bool $terminated = true;

    public function enter_php(array &$tokens, bool $with_echo): void
    {
        if (static::DEBUG) {
            fwrite($this->stream, '/* enter */');
        }

        if ($this->just_left) {
            $this->suppress = true;

            if (!$this->terminated) {
                if (static::DEBUG) {
                    fwrite($this->stream, '/* terminate */');
                }

                fwrite($this->stream, ';');
            }

            if (static::DEBUG) {
                fwrite($this->stream, '/* flush inside */');
            }

            $this->flushBuffer('inside');

            if (static::DEBUG) {
                fwrite($this->stream, '/* flush outside */');
            }

            $this->flushBuffer('outside');
        }

        $this->in_php = true;
        $this->just_entered = true;
        $this->leaving = $this->just_left = false;
    }

    public function handle_tokens(array &$tokens): void
    {
        $token = array_shift($tokens);
        $name = $token->getTokenName();

        if ($this->suppress) {
            $this->suppress = false;

            return;
        }

        if ($this->leaving) {
            $this->flushBuffer('inside');
            $this->flushBuffer('outside');

            fwrite($this->stream, preg_replace('/^\?>/', '', $token->text));

            $this->just_left = true;
            $this->leaving = false;
            $this->in_php = false;

            return;
        }

        if ($this->just_left) {
            if (!trim($token->text)) {
                $this->buffers['outside'][] = $token->text;
            } else {
                $this->just_left = false;
                $this->has_statement = false;
                $this->terminated = true;

                fwrite($this->stream, '?>');

                fwrite($this->stream, $token->text);
            }

            return;
        }

        if ($this->just_entered) {
            $this->just_entered = false;
        } elseif ($this->in_php) {
            if (static::DEBUG) {
                fwrite($this->stream, '/* some php */');
            }

            if (in_array($name, ['T_COMMENT', 'T_DOC_COMMENT'])) {
                $this->buffers['inside'] = array_merge($this->buffers['inside'] ?? [], $this->buffers['outside'] ?? [], [$token->text]);
                $this->buffers['outside'] = [];

                return;
            }

            if ($name == 'T_WHITESPACE') {
                $this->buffers['outside'][] = $token->text;

                return;
            }

            $this->flushBuffer('inside');
            $this->flushBuffer('outside');

            if (!$this->has_statement) {
                $this->has_statement = true;
            }

            $this->terminated = $this->is_terminator($token);

            if (static::DEBUG) {
                fwrite($this->stream, $this->terminated ? '/* terminated */' : '/* unterminated */');
            }
        }

        fwrite($this->stream, $token->text);
    }

    protected function getCleanBuffer(string $name = 'html'): string
    {
        $rendered = implode('', $this->buffers[$name]);

        $this->buffers[$name] = [];

        return $rendered;
    }

    protected function flushBuffer(string $name = 'html'): void
    {
        fwrite($this->stream, $this->getCleanBuffer($name));
    }

    public function leave_php(array &$tokens): void
    {
        if (static::DEBUG) {
            fwrite($this->stream, '/* leave */');
            fwrite($this->stream, '/* flush inside & outside */');
        }

        $this->flushBuffer('inside');
        $this->flushBuffer('outside');

        $this->leaving = true;
    }

    public function set_signaller(signaller $signaller): void
    {
        $this->signaller = $signaller;
    }

    public function set_output_stream($stream): void
    {
        $this->stream = $stream;
    }

    public function is_terminator(object $token): bool
    {
        $name = $token->getTokenName();

        if (in_array($name, ['T_DOC_COMMENT', 'T_COMMENT'])) {
            return !$this->phpbits;
        }

        if (
            $this->signaller->has($this->phpbits, ['T_COMMENT']) &&
            $this->signaller->has_only($this->phpbits, ['T_WHITESPACE', 'T_COMMENT'])
        ) {
            return true;
        }

        if ($name == ':') {
            if ($this->just_opened_switch) {
                $this->just_opened_switch = false;

                return false;
            }

            if ($this->fn_level) {
                $this->fn_level--;

                return false;
            }

            if ($this->ternary_level) {
                $this->ternary_level--;

                return false;
            }

            return true;
        }

        if ($name == ';') {
            if ($this->for_level) {
                $this->for_level--;

                return false;
            }

            return true;
        }

        return false;
    }
}
