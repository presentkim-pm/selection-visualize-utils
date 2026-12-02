<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\utils\selectionvisualize;

use kim\present\clientblockutils\ClientBlocks;
use pocketmine\block\Block;
use pocketmine\block\BlockBreakInfo as BreakInfo;
use pocketmine\block\BlockIdentifier as BID;
use pocketmine\block\BlockTypeIds as Ids;
use pocketmine\block\BlockTypeInfo as TypeInfo;
use pocketmine\block\Opaque;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\data\bedrock\block\BlockStateNames;
use pocketmine\data\bedrock\block\BlockStateStringValues;
use pocketmine\data\bedrock\block\BlockTypeNames;
use pocketmine\data\bedrock\block\convert\BlockStateWriter;
use pocketmine\plugin\PluginBase;
use pocketmine\world\format\io\GlobalBlockStateHandlers;

/**
 * Registers and caches the custom structure block type used for selection
 * visualization; exposes its network ID for packet serialization.
 */
final class SelectionVisualizeUtils{

    private static ?Block $block = null;

    private function __construct(){
        // NOOP
    }

    /**
     * Registers the client block overlay listener that paints {@see Selection} and {@see BlockPreview} blocks again
     * after a chunk resend or a change of the real block. Call once from your plugin's onEnable(); idempotent.
     * Without it everything still works, but a resent chunk hides the blocks until they are sent again.
     */
    public static function register(PluginBase $plugin) : void{
        ClientBlocks::register($plugin);
    }

    /**
     * Returns the internal structure block used to visualize selections.
     * First call registers the block type with the runtime; later calls return the same block.
     *
     * Side effect: first call registers the block with GlobalBlockStateHandlers and RuntimeBlockStateRegistry.
     *
     * @internal
     */
    public static function getBlock() : Block{
        if(self::$block !== null){
            return self::$block;
        }

        $block = new Opaque(new BID(Ids::newId()), "Structure Block", new TypeInfo(BreakInfo::instant()));
        GlobalBlockStateHandlers::getSerializer()->map(
            $block,
            fn() => BlockStateWriter::create(BlockTypeNames::STRUCTURE_BLOCK)->writeString(
                BlockStateNames::STRUCTURE_BLOCK_TYPE,
                BlockStateStringValues::STRUCTURE_BLOCK_TYPE_DATA
            )
        );
        RuntimeBlockStateRegistry::getInstance()->register($block);
        return self::$block = $block;
    }

    /**
     * Returns the network ID of the internal structure block used to visualize selections.
     *
     * @return int Network block ID for UpdateBlockPacket, etc.
     *
     * @internal
     */
    public static function getBlockNetworkId() : int{
        return ClientBlocks::networkId(self::getBlock());
    }
}
