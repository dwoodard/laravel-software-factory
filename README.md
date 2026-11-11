
## AI models in development

Use local models for testing so no paid tokens are spent. `.env` sets `LSF_AI_PROVIDER=ollama` and `LSF_AI_MODEL=gemma3:4b`. Avoid Ollama models ending in `:cloud`, they are hosted. LM Studio runs at http://localhost:1234 if you prefer it.

## Using the factory client

```bash
php artisan lsf:token admin@admin.com        # prints a token
lsf login --url=https://laravel-software-factory.test --token=<token>
cd ~/projects/any-project
lsf init
lsf factory create billing
lsf factory use billing
lsf open                                     # opens the three-pane client (link works once, 60 seconds)
```

Project access follows membership. Add someone with `php artisan lsf:grant <email> <project-uuid> --role=member`.

Recovery runs through the scheduler (`lsf:reconcile`, every minute). Run `php artisan schedule:work` in development, or `composer run dev` if it includes the scheduler. Without it, interrupted runs stay in `running`.
