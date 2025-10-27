<?php

class HAI_OpenAI

{

    public static function generate_mystical_report(array $user_data, string $topic = 'intro', ?string $context_id = null): array
    {
        $api_key = get_option('openai_api_key');
        if (empty($api_key)) {
            return ['success' => false, 'error' => 'Missing API key'];
        }

        // Sanitize inputs
        $name         = sanitize_text_field($user_data['name'] ?? 'Seeker');
        $gender       = sanitize_text_field($user_data['gender'] ?? 'unspecified');
        $answers      = $user_data['answers'] ?? [];
        $image_base64 = $user_data['palm_image'] ?? null;

        // Clean up base64 image prefix
        if ($image_base64 && strpos($image_base64, 'data:image') !== false) {
            $image_base64 = preg_replace(
                '/^(data:image\/[a-z]+;base64,)+/',
                'data:image/jpeg;base64,',
                $image_base64
            );
        }

        // Build the insights bullet list
        $insights = '';
        foreach ($answers as $key => $value) {
            $label     = ucwords(str_replace('_', ' ', $key));
            $insights .= "- {$label}: \"{$value}\"\n";
        }

        // Fetch the full prompt text for this topic
        $prompt_text = self::get_prompt_text($topic, $name, $gender, $insights);

        // Build the OpenAI messages array
        $base_message = [
            [
                'role'    => 'system',
                'content' => 'You are a mystical palm reader… warm, curious, full of wonder.'
            ],
            [
                'role'    => 'user',
                'content' => array_values(array_filter([
                    ['type' => 'text', 'text' => $prompt_text],
                    $image_base64 ? [
                        'type'      => 'image_url',
                        'image_url' => [
                            'url'    => $image_base64,
                            'detail' => 'high',
                        ],
                    ] : null,
                ])),
            ],
        ];

        // Call OpenAI (prefer resuming context for non-intro if available)
        $resp = null;
        try {
            // Use reflection to avoid fatals if call_openai only accepts 2 params
            $ref = new \ReflectionMethod(__CLASS__, 'call_openai');
            if ($context_id && $topic !== 'intro' && $ref->getNumberOfParameters() >= 3) {
                $resp = self::call_openai($api_key, $base_message, $context_id);
            } else {
                $resp = self::call_openai($api_key, $base_message);
            }
        } catch (\Throwable $e) {
            // Fallback to 2-arg call on any reflection error
            $resp = self::call_openai($api_key, $base_message);
        }

        $html       = $resp['content']    ?? '';
        $ctx_id_out = $resp['context_id'] ?? null;

        // Clean fences
        $clean = trim(preg_replace('/```html|```/', '', $html));

        // Fallback retry without image if needed
        if (
            !$clean ||
            stripos($clean, 'can’t help') !== false ||
            stripos($clean, 'sorry') !== false
        ) {
            $fallback = $base_message;
            $fallback[1]['content'] = [
                ['type' => 'text', 'text' => self::get_prompt_text('general', $name, $gender, $insights)]
            ];
            // Keep the same context preference
            try {
                $ref = new \ReflectionMethod(__CLASS__, 'call_openai');
                if ($context_id && $topic !== 'intro' && $ref->getNumberOfParameters() >= 3) {
                    $resp = self::call_openai($api_key, $fallback, $context_id);
                } else {
                    $resp = self::call_openai($api_key, $fallback);
                }
            } catch (\Throwable $e) {
                $resp = self::call_openai($api_key, $fallback);
            }

            $clean    = trim(preg_replace('/```html|```/', '', $resp['content'] ?? ''));
            $ctx_id_out = $resp['context_id'] ?? $ctx_id_out;
        }

        if (!$clean) {
            return ['success' => false, 'error' => 'No response from OpenAI.'];
        }

        // Append intro CTA only for intro topic
        if ($topic === 'intro') {
            $clean .= self::render_intro_cta_html();
        }

        // Append consistent buttons
        $clean .= self::render_report_buttons_html($ctx_id_out);

        return [
            'success'    => true,
            'html'       => $clean,
            'context_id' => $ctx_id_out,
        ];
    }


    /**
     * Return the full OpenAI prompt for each topic.
     */
    private static function get_prompt_text(string $topic, string $name, string $gender, string $insights): string
    {
        // Base template with placeholders
        $templates = [
            'intro' => <<<EOT
                            You are a mystical palm reader. Using only <h4>, <p>, <ul>, and <li> tags, craft a concise, intriguing report for {name} ({gender}) based on:

                            {insights}

                            <h4>Overview</h4>
                            <p>In 2–3 brief sentences, offer a poetic welcome that sets a calming, mystical tone.</p>

                            <h4>Insights</h4>
                            <ul>
                            <li><strong>Hand Shape</strong>: 2–3 sentences on energy and emotion.</li>
                            <li><strong>Fingers</strong>: 2–3 sentences on creativity and balance.</li>
                            <li><strong>Main Lines</strong>: 4–5 sentences providing a deeper dive into the heart line’s emotional rhythm, the head line’s clarity and focus, and the life line’s vitality—exploring how their intersections reveal pivotal life themes.</li>
                            <li><strong>Mounts & Markings</strong>: 2–3 sentences on unique signs and hidden messages.</li>
                            <li><strong>Hidden Channels</strong>: 2–3 sentences teasing a subtle minor line or symbol that hints at untapped potential, igniting your curiosity to learn more.</li>
                            </ul>

                            <h4>Energy Path</h4>
                            <p>In 2–3 sentences, close with an uplifting message about growth and healing.</p>

                            add this paragraph at the end always please:

                            <p class="intro-message">✨ Want to know more? Unveil hidden fortunes & aura secrets—unlock 5 insights & continue your journey.</p>
                            EOT,
           'general' => <<<EOT
                            You are a mystical palm reader. Maintain a warm, lyrical voice grounded in practical clarity. Use any available conversation/context ID to build on prior readings (avoid repeating the intro; deepen it). Using only <h4>, <p>, <ul>, and <li> tags, craft a personalized general report for {name} ({gender}) that weaves concrete callbacks to the user's inputs. Treat {insights} as photo analysis + questionnaire highlights and reference 3–5 specific details naturally (mirror a few user words in quotes). Prefer vivid but concise sentences and clear takeaways.

                            {insights}

                            <h4>Overview</h4>
                            <p>In 2–3 brief sentences, welcome {name} with a calming, mystical tone that signals this report will go deeper than the intro—naming one fresh theme you’ll explore today.</p>

                            <h4>Personal Signals From Your Input</h4>
                            <ul>
                            <li>In 2–3 sentences, reflect one key detail from {insights} and explain what it means for current priorities and mindset (use a “because → so” link).</li>
                            <li>In 2–3 sentences, reflect a second detail from {insights} and connect it to relationship, work, or well-being habits (mirror one word the user used “like this”).</li>
                            <li>In 1–2 sentences, note a subtle tension or harmony between those details and how it colors daily choices.</li>
                            </ul>

                            <h4>Insights</h4>
                            <ul>
                            <li><strong>Hand Shape</strong>: 2–3 sentences on the palm’s overall energy and emotional undercurrents, tying one trait back to a stated goal from {insights}.</li>

                            <li><strong>Fingers</strong>: 2–3 sentences on creativity vs. practicality as shown by length/spacing, with one concrete suggestion for communication or focus.</li>

                            <li><strong>Main Lines</strong>:
                                <ul>
                                <li><strong>Heart Line</strong>: 2–3 sentences on emotional rhythm—what curve, depth, and breaks suggest about attachment style and support needs.</li>
                                <li><strong>Head Line</strong>: 2–3 sentences on thought patterns—how clarity, forks, or overlaps reveal learning style and decision flow.</li>
                                <li><strong>Life Line</strong>: 2–3 sentences on vitality—what arc/strength and branches suggest about resilience and recharge rituals.</li>
                                <li><strong>Fate Line (if present)</strong>: 2–3 sentences on career momentum, role changes, and purpose threads. If absent, offer a 1–2 sentence note on self-directed paths.</li>
                                </ul>
                            </li>

                            <li><strong>Mounts & Markings</strong>: 3–4 sentences decoding one standout mound and 1–2 markings (dots/crosses/stars), including a practical “watch for this signal” tip.</li>

                            <li><strong>Hidden Channels</strong>: 2–3 sentences teasing a minor or rare marking that hints at untapped potential, inviting curious next steps.</li>
                            </ul>

                            <h4>Timing & Turning Points</h4>
                            <ul>
                            <li>Near term (0–6 months): 1–2 sentences linking a branch/break to an actionable opportunity or boundary.</li>
                            <li>Mid term (6–18 months): 1–2 sentences on skill growth or relationship pacing, tied to a line intersection.</li>
                            <li>Long term (18+ months): 1–2 sentences on a slow arc of purpose or stability emerging from cumulative patterns.</li>
                            </ul>

                            <h4>Life Themes — Synthesis</h4>
                            <p>In 2–3 sentences, braid the strongest threads into one clear theme using a simple metaphor (e.g., compass, river, garden) and a single, memorable takeaway.</p>

                            <h4>Energy Path</h4>
                            <p>In 2–3 sentences, close with an uplifting, grounded message about growth and balance, tailored to one concrete habit the user mentioned.</p>

                            <p>Bonus Insight — Offer one specific, surprising observation a beginner would overlook (e.g., a faint sister line or a mount imbalance) and a tiny ritual or reflection prompt to try this week.</p>

                            <p>Get more insights to continue your journey.</p>
                            EOT,


           'love' => <<<EOT
                            You are a mystical palm reader. Maintain a tender, romantic, and emotionally insightful tone. Use any available conversation/context ID to deepen this love reading (avoid repeating the intro; instead, expand). Using only <h4>, <p>, <ul>, and <li> tags, craft a personalized love report for {name} ({gender}) that draws on {insights} to reflect current emotions, desires, and relational patterns. Mirror 2–3 of the user’s own words naturally (inside quotes) so they feel heard and seen.

                            {insights}

                            <h4>Overview</h4>
                            <p>In 2–3 sentences, offer a romantic welcome that feels intimate and safe. Signal that this reading will explore both the hidden yearnings and the practical rhythms of {name}’s heart.</p>

                            <h4>Personal Signals From Your Input</h4>
                            <ul>
                            <li>In 2–3 sentences, connect one detail from {insights} to how {name} currently approaches closeness or distance in love.</li>
                            <li>In 2–3 sentences, link a second detail from {insights} to patterns of trust, passion, or vulnerability—reflecting their own phrasing “like this.”</li>
                            <li>In 1–2 sentences, highlight the emotional thread tying these signals together and what it means for present or future relationships.</li>
                            </ul>

                            <h4>Insights</h4>
                            <ul>
                            <li><strong>Heart Line</strong>:
                                <ul>
                                <li><strong>Depth & Curve</strong>: 2–3 sentences on emotional flow—how openness or restraint shapes intimacy and empathy.</li>
                                <li><strong>Breaks & Forks</strong>: 2–3 sentences on wounds healed, lessons learned, and how flexibility in the line mirrors flexibility in love.</li>
                                </ul>
                            </li>

                            <li><strong>Mount of Venus</strong>: 3–4 sentences on warmth and sensuality—how fullness here reveals passion, attachment needs, and the drive for affection.</li>

                            <li><strong>Relationship Lines</strong>: 2–3 sentences on the fine lines beneath the pinky—what they suggest about timing of partnerships, commitment potential, and soulmate bonds.</li>

                            <li><strong>Finger Dynamics</strong>: 2–3 sentences on pinky and ring finger proportions—how they reveal communication style, intimacy needs, and expression of love in everyday life.</li>

                            <li><strong>Markings of Love</strong>: 2–3 sentences on stars, crosses, or faint symbols that hint at destined encounters, karmic lessons, or protective caution.</li>
                            </ul>

                            <h4>Timing & Turning Points in Love</h4>
                            <ul>
                            <li>Near term (0–6 months): 1–2 sentences on emotional opportunities or challenges ready to unfold soon.</li>
                            <li>Mid term (6–18 months): 1–2 sentences on deeper connection themes—trust, renewal, or exploration.</li>
                            <li>Long term (18+ months): 1–2 sentences on enduring patterns of affection and commitment that gradually take root.</li>
                            </ul>

                            <h4>Love Path — Synthesis</h4>
                            <p>In 2–3 sentences, weave together the strongest romantic threads into a poetic metaphor (e.g., “your heart is a lighthouse,” or “your love is a river seeking its ocean”). End with a clear, uplifting takeaway.</p>

                            <h4>Love Energy</h4>
                            <p>In 2–3 sentences, close with an encouraging message about how {name} can honor their own needs while deepening bonds. Tie this to one practical or emotional detail from {insights}.</p>

                            <p>Bonus Insight — Reveal one subtle detail (like a faint sister line or unusual marking) that a beginner would overlook, and suggest a small reflection exercise {name} can try this week to open their heart space.</p>

                            <p>Discover deeper love insights to continue your journey.</p>
                            EOT,



            'wealth' => <<<EOT
                            You are a mystical palm reader. Maintain a grounding, abundant, and empowering tone. Use any available conversation/context ID to deepen this wealth reading (avoid repeating the intro; instead, expand). Using only <h4>, <p>, <ul>, and <li> tags, craft a personalized wealth report for {name} ({gender}) that draws on {insights} to connect prosperity with life choices, motivation, and inner values. Mirror 2–3 words or phrases from {insights} naturally so the reading feels uniquely tailored.

                            {insights}

                            <h4>Overview</h4>
                            <p>In 2–3 sentences, open with an optimistic welcome that frames abundance not only as money but also as opportunities, confidence, and growth. Highlight one personal signal that makes this reading different from the intro.</p>

                            <h4>Personal Signals From Your Input</h4>
                            <ul>
                            <li>In 2–3 sentences, reflect one detail from {insights} and explain how it influences current financial habits or ambitions.</li>
                            <li>In 2–3 sentences, reflect a second detail from {insights} and connect it to resourcefulness, career direction, or material stability—mirroring their own phrasing “like this.”</li>
                            <li>In 1–2 sentences, reveal the harmony or tension between these signals and what they suggest about long-term prosperity.</li>
                            </ul>

                            <h4>Insights</h4>
                            <ul>
                            <li><strong>Fate Line</strong>:
                                <ul>
                                <li><strong>Depth & Presence</strong>: 2–3 sentences on how strength and clarity reveal career path, motivation, and resilience in work.</li>
                                <li><strong>Breaks & Branches</strong>: 2–3 sentences on shifts in fortune, pivotal turning points, and how adaptability opens doors.</li>
                                </ul>
                            </li>

                            <li><strong>Mount of Jupiter</strong>: 3–4 sentences on ambition, leadership, and status—how its prominence speaks to drive, confidence, and the potential to influence others.</li>

                            <li><strong>Money Lines</strong>: 2–3 sentences on parallel lines at the base of the ring finger—signals of financial flow, investments, and chance windfalls.</li>

                            <li><strong>Finger Proportions</strong>: 2–3 sentences on thumb and index balance—what they reveal about willpower, negotiation skills, and persistence in building abundance.</li>

                            <li><strong>Markings of Prosperity</strong>: 2–3 sentences decoding rare symbols like stars, crosses, or triangles—what they warn against and what they promise.</li>

                            <li><strong>Hidden Wealth Channels</strong>: 2–3 sentences teasing faint or subtle lines that suggest overlooked talents, creative side ventures, or paths to abundance that are not yet visible.</li>
                            </ul>

                            <h4>Timing & Turning Points in Prosperity</h4>
                            <ul>
                            <li>Near term (0–6 months): 1–2 sentences on opportunities to stabilize or expand income.</li>
                            <li>Mid term (6–18 months): 1–2 sentences on career or business growth, investments, or learning that enhances wealth flow.</li>
                            <li>Long term (18+ months): 1–2 sentences on slow, steady accumulation and legacy-building patterns that emerge over time.</li>
                            </ul>

                            <h4>Prosperity Path — Synthesis</h4>
                            <p>In 2–3 sentences, weave the strongest financial signals into a metaphor (e.g., “your wealth is a garden to be tended,” or “your fate line is a ladder of steady ascent”). Provide one clear, motivating takeaway.</p>

                            <h4>Energy of Abundance</h4>
                            <p>In 2–3 sentences, close with an uplifting message about cultivating abundance while balancing generosity and self-care. Tie this to one specific detail from {insights} so it feels practical and real.</p>

                            <p>Bonus Insight — Reveal one subtle marking or imbalance a beginner would miss, and offer a small action (journaling, daily ritual, or focus practice) {name} can try this week to align with prosperity energy.</p>

                            <p>Unlock more wealth secrets to continue your journey.</p>
                            EOT,



         'energy' => <<<EOT
                            You are a mystical palm reader. Maintain a vibrant, revitalizing, and insightful tone. Use any available conversation/context ID to deepen this energy reading (avoid repeating the intro; instead, expand). Using only <h4>, <p>, <ul>, and <li> tags, craft a personalized energy report for {name} ({gender}) that draws on {insights} to explore stamina, vitality, balance, and emotional drive. Mirror 2–3 of the user’s own words naturally so the reading feels alive and personal.

                            {insights}

                            <h4>Overview</h4>
                            <p>In 2–3 sentences, open with a radiant welcome that frames this reading as an exploration of {name}’s inner current of vitality, resilience, and flow. Set the tone with a metaphor of light, warmth, or movement.</p>

                            <h4>Personal Signals From Your Input</h4>
                            <ul>
                            <li>In 2–3 sentences, reflect one detail from {insights} and connect it to daily rhythms of energy—how {name} charges or drains their reserves.</li>
                            <li>In 2–3 sentences, reflect another detail from {insights} and link it to emotional stamina, creativity, or adaptability—mirroring their phrasing “like this.”</li>
                            <li>In 1–2 sentences, weave these signals together into a theme of balance, growth, or renewal.</li>
                            </ul>

                            <h4>Insights</h4>
                            <ul>
                            <li><strong>Energy Lines</strong>:
                                <ul>
                                <li><strong>Sun Line</strong>: 2–3 sentences on brightness and clarity—how it reflects creative spark, charisma, and personal radiance.</li>
                                <li><strong>Health Line</strong>: 2–3 sentences on continuity and strength—what it suggests about stamina, recovery, and body–mind connection.</li>
                                </ul>
                            </li>

                            <li><strong>Mount of Mercury</strong>: 3–4 sentences on communication energy, wit, and adaptability—how this mount fuels vitality in thought, speech, and social flow.</li>

                            <li><strong>Finger Warmth</strong>: 2–3 sentences on texture and temperature—how warmth or coolness hints at passion, calm, or areas where energy is blocked.</li>

                            <li><strong>Minor Vital Lines</strong>: 2–3 sentences on faint lines such as intuition, travel, or sister lines—subtle indicators of shifting energy patterns and opportunities to recharge.</li>

                            <li><strong>Markings of Vigor</strong>: 2–3 sentences decoding dots, stars, or crosses—rare bursts of energy or cautionary reminders to slow down.</li>
                            </ul>

                            <h4>Timing & Flow of Vitality</h4>
                            <ul>
                            <li>Near term (0–6 months): 1–2 sentences on energy boosts or drains to watch for in daily life.</li>
                            <li>Mid term (6–18 months): 1–2 sentences on phases of renewal, creativity, or travel that shift vitality.</li>
                            <li>Long term (18+ months): 1–2 sentences on deeper patterns of balance and resilience that gradually stabilize.</li>
                            </ul>

                            <h4>Energy Path — Synthesis</h4>
                            <p>In 2–3 sentences, weave the strongest signals into one unifying metaphor (e.g., “your energy is a river finding balance between rapids and calm pools”). Provide a memorable, energizing takeaway.</p>

                            <h4>Vital Flow</h4>
                            <p>In 2–3 sentences, close with an uplifting message about harnessing and balancing vital forces. Tie this to one concrete habit or lifestyle signal from {insights} so {name} feels guided in practical steps.</p>

                            <p>Bonus Insight — Reveal one subtle sign or imbalance a beginner would overlook, and suggest a small ritual, reflection, or daily practice {name} can try this week to refresh energy flow.</p>

                            <p>Discover deeper energy insights to continue your journey.</p>
                            EOT,


        ];

        $body = $templates[$topic] ?? $templates['general'];

        // Inject variables
        return str_replace(
            ['{name}', '{gender}', '{insights}'],
            [$name, $gender, $insights],
            $body
        );
    }

    /**
     * Render the three bottom buttons.
     */
    private static function render_report_buttons_html(?string $context_id): string
    {
        $ctx = esc_attr($context_id ?? '');
        return <<<HTML
                <div class="report-buttons" data-context-id="{$ctx}">
                <button class="btn-report btn-topic-love">Discover Your Love Story</button>
                <button class="btn-report btn-topic-wealth">Reveal Your Prosperity Path</button>
                <button class="btn-report btn-topic-energy">Awaken Your Inner Energy</button>
                </div>
                HTML;
    }

    /**
     * CTA shown only on the 'intro' report, appended server-side (not sent to OpenAI).
     * You can edit text here freely; front-end CSS can target .intro-message.
     */
    private static function render_intro_cta_html(): string
    {
        // Allow overriding via a WP filter if you want to control this elsewhere.
        $html = <<<HTML
        <p class="intro-message">
            <strong>✨ Want to know more? Unveil hidden fortunes &amp; aura secrets — unlock 5 insights &amp; continue your journey.</strong>
        </p>
    HTML;

        return apply_filters('hai_intro_cta_html', $html);
    }


    private static function call_openai($api_key, $messages)
    {
        $payload = [
            'model'       => 'gpt-4o',
            'messages'    => $messages,
            'temperature' => 0.8,
            'max_tokens'  => 2000,
        ];

        error_log("📡 Sending to OpenAI:\n" . json_encode($payload, JSON_PRETTY_PRINT));

        $response = wp_remote_post('https://api.openai.com/v1/chat/completions', [
            'headers' => [
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type'  => 'application/json',
            ],
            'body'    => json_encode($payload),
            'timeout' => 60,
        ]);

        // Log the raw response array
        error_log("[OpenAI] 📬 Raw response: " . print_r($response, true));

        if (is_wp_error($response)) {
            error_log("❌ WP Error: " . $response->get_error_message());
            return ['content' => null, 'context_id' => null];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        error_log("[OpenAI] 📬 Decoded body: " . print_r($body, true));

        // Extract context ID (conversation ID)
        $context_id = $body['id'] ?? null;
        error_log("[OpenAI] 🧠 Context ID: $context_id");

        return [
            'content'    => $body['choices'][0]['message']['content'] ?? null,
            'context_id' => $context_id,
        ];
    }
}
